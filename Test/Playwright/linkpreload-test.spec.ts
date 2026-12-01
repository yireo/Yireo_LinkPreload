import {
    test,
    expect,
    configureLinkPreload,
    builtInCacheConfig,
    gotoCached,
    gotoUncached,
    getLinkHeader,
    getLinkEntries,
    expectValidPreloadEntries,
    getInsertedPreloadTags,
    expectNoDuplicates,
    toAbsoluteUrl,
    getCookieValue,
    expectCachedLayoutPreloads,
    expectCookieKeepsCachedPreloads,
} from '@yireo-linkpreload/linkpreload';

const layoutPreloads = {
    '/jquery.js': 'script',
    '/mage/dataPost.js': 'script',
    '/mage/bootstrap.js': 'script',
};

test.describe('LinkPreload (Luma)', function () {
    test('adds a valid Link header with the primary resources', async function ({page, pageErrors}) {
        await configureLinkPreload(page);
        const response = await gotoUncached(page);
        expect(await response.headerValue('x-yireo-linkpreload')).toBeNull();
        const entries = await getLinkEntries(response);

        expectValidPreloadEntries(entries);
        const urls = entries.map(entry => entry.url);
        expect(urls.some(url => url.endsWith('/requirejs/require.js')), 'require.js in ' + urls.join(', ')).toBe(true);
        expect(urls.some(url => url.endsWith('/css/styles-m.css')), 'styles-m.css in ' + urls.join(', ')).toBe(true);
        expect(urls.some(url => url.endsWith('/jquery.js')), 'jquery.js in ' + urls.join(', ')).toBe(true);
        expect(entries.find(entry => entry.url.endsWith('/css/styles-m.css'))?.params.as).toBe('style');
        expect(entries.find(entry => entry.url.endsWith('/requirejs/require.js'))?.params.as).toBe('script');
        expect(pageErrors).toEqual([]);
    });

    test('keeps layout preloads in the Link header and HTML on a cache hit', async function ({page}) {
        await configureLinkPreload(page, builtInCacheConfig);

        await expectCachedLayoutPreloads(page, await gotoCached(page), layoutPreloads);
    });

    test('removes preload header entries but keeps preload tags on a cache hit with the cookie', async function ({page}) {
        await configureLinkPreload(page, {...builtInCacheConfig, 'system/yireo_linkpreload/use_cookie': 1});

        expect(await getCookieValue(page, 'linkpreload')).toBeUndefined();
        const response = await gotoCached(page);
        const tags = await expectCachedLayoutPreloads(page, response, layoutPreloads);
        await expect.poll(() => getCookieValue(page, 'linkpreload'), {message: 'Cookie "linkpreload"'}).toBe('1');

        await expectCookieKeepsCachedPreloads(page, response, tags);
    });

    test('only adds resources that exist', async function ({page}) {
        await configureLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        for (const entry of entries) {
            const url = toAbsoluteUrl(page, entry.url);
            const response = await page.request.get(url);
            expect(response.status(), 'Status of ' + url).toBe(200);
        }
    });

    test('inserts preload tags after the title that match the Link header', async function ({page}) {
        await configureLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        const tags = await getInsertedPreloadTags(page);
        expect(tags.length, 'Number of inserted preload tags').toBeGreaterThan(0);

        const tagUrls = tags.map(tag => tag.href);
        for (const entry of entries) {
            expect(tagUrls, 'Preload tag for ' + entry.url).toContain(toAbsoluteUrl(page, entry.url));
            const tag = tags.find(tag => tag.href === toAbsoluteUrl(page, entry.url));
            expect(tag?.as, 'as of preload tag ' + entry.url).toBe(entry.params.as);
        }
    });

    test('preloads styles-l for wide screens only and skips the print stylesheet', async function ({page}) {
        await configureLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));
        const media = 'screen and (min-width: 768px)';

        const stylesL = entries.find(entry => entry.url.endsWith('/css/styles-l.css'));
        expect(stylesL?.params.media, 'media of styles-l.css').toBe(media);
        expect(entries.find(entry => entry.url.endsWith('/css/styles-m.css'))?.params.media).toBeUndefined();
        expect(entries.some(entry => entry.url.endsWith('/css/print.css')), 'print.css in Link header').toBe(false);

        const tags = await getInsertedPreloadTags(page);
        expect(tags.find(tag => tag.href.endsWith('/css/styles-l.css'))?.media, 'media of styles-l.css tag').toBe(media);
        expect(tags.some(tag => tag.href.endsWith('/css/print.css')), 'print.css preload tag').toBe(false);
    });

    test('adds every resource only once', async function ({page}) {
        await configureLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        expectNoDuplicates(entries.map(entry => toAbsoluteUrl(page, entry.url)), 'Duplicate Link entries');
        expectNoDuplicates((await getInsertedPreloadTags(page)).map(tag => tag.href), 'Duplicate preload tags');
    });

    test('does not preload resources that are not used', async function ({page, pageErrors, preloadWarnings}) {
        await configureLinkPreload(page);
        await gotoUncached(page);
        await page.waitForLoadState('load');
        await page.waitForTimeout(5000);

        expect(preloadWarnings).toEqual([]);
        expect(pageErrors).toEqual([]);
    });

    test('does nothing when disabled', async function ({page}) {
        await configureLinkPreload(page, {'system/yireo_linkpreload/enabled': 0});
        const response = await gotoUncached(page);

        expect(await getLinkHeader(response)).toBe('');
        expect(await getInsertedPreloadTags(page)).toEqual([]);
        await expect(page.locator('link[rel="preload"][as="script"]')).toHaveCount(0);
        await expect(page.locator('link[rel="preload"][as="style"]')).toHaveCount(0);
    });

    test('applies the maximum number of links', async function ({page}) {
        await configureLinkPreload(page, {
            'system/yireo_linkpreload/max_links': 2,
            'system/yireo_linkpreload/max_header_length': 0,
        });
        const entries = await getLinkEntries(await gotoUncached(page));

        expect(entries).toHaveLength(2);
    });

    test('applies the maximum header length', async function ({page}) {
        await configureLinkPreload(page, {
            'system/yireo_linkpreload/max_links': 0,
            'system/yireo_linkpreload/max_header_length': 200,
        });
        const header = await getLinkHeader(await gotoUncached(page));

        expect(header).not.toBe('');
        expect(header.length).toBeLessThanOrEqual(200);
    });

    test('skips stylesheets when critical CSS is enabled', async function ({page}) {
        await configureLinkPreload(page, {'dev/css/use_css_critical_path': 1});
        const entries = await getLinkEntries(await gotoUncached(page));

        expect(entries.filter(entry => entry.params.as === 'style')).toEqual([]);
        expect(entries.some(entry => entry.params.as === 'script')).toBe(true);
    });

    test('only adds the Link header on the first visit when using a cookie', async function ({page}) {
        await configureLinkPreload(page, {'system/yireo_linkpreload/use_cookie': 1});

        expect(await getCookieValue(page, 'linkpreload')).toBeUndefined();
        const firstResponse = await gotoUncached(page);
        expect(await getLinkHeader(firstResponse)).not.toBe('');
        const tags = await getInsertedPreloadTags(page);
        expect(tags.length).toBeGreaterThan(0);

        await expect.poll(() => getCookieValue(page, 'linkpreload'), {message: 'Cookie "linkpreload"'}).toBe('1');

        const secondResponse = await gotoUncached(page);
        expect(await getLinkHeader(secondResponse)).toBe('');
        expect(await getInsertedPreloadTags(page)).toEqual(tags);
    });

    test('ignores the cookie when not using a cookie', async function ({page, baseURL}) {
        await configureLinkPreload(page, {'system/yireo_linkpreload/use_cookie': 0});
        await page.context().addCookies([{name: 'linkpreload', value: '1', url: baseURL!}]);

        expect(await getLinkHeader(await gotoUncached(page))).not.toBe('');
    });

    test('does not add a Link header to JSON responses', async function ({page}) {
        await configureLinkPreload(page);
        const response = await page.request.get('/customer/section/load/?sections=cart&nocache=' + Date.now());

        expect(response.headers()['content-type']).toContain('application/json');
        expect(await getLinkHeader(response)).toBe('');
    });

    test('does not add a Link header to redirects', async function ({page}) {
        await configureLinkPreload(page);
        const response = await page.request.get('/customer/account/?nocache=' + Date.now(), {maxRedirects: 0});

        expect(response.status()).toBeGreaterThanOrEqual(300);
        expect(response.status()).toBeLessThan(400);
        expect(await getLinkHeader(response)).toBe('');
    });
});
