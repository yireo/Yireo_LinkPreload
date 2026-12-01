import {
    test,
    expect,
    configureHyvaLinkPreload,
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
    getCspNonces,
    expectCachedLayoutPreloads,
    expectCookieKeepsCachedPreloads,
} from '@yireo-linkpreload/linkpreload';

/**
 * Hyva variant of linkpreload-test.spec.ts: Every configure call goes through configureHyvaLinkPreload(), because the
 * configure endpoint falls back to Magento/luma when no theme is given.
 */

const layoutPreloads = {'/css/styles.css': 'style'};
const layoutOnlyStylesCacheConfig = {...builtInCacheConfig, 'dev/css/use_css_critical_path': 1};

test.describe('LinkPreload (Hyva)', function () {
    test('adds a valid Link header with the Hyva stylesheet', async function ({page, pageErrors}) {
        await configureHyvaLinkPreload(page);
        const response = await gotoUncached(page);
        expect(await response.headerValue('x-yireo-linkpreload')).toBeNull();
        const entries = await getLinkEntries(response);

        expectValidPreloadEntries(entries);
        const styles = entries.filter(entry => entry.url.endsWith('/css/styles.css'));
        expect(styles, 'css/styles.css in Link header').toHaveLength(1);
        expect(styles[0].params.as).toBe('style');
        expect(pageErrors).toEqual([]);
    });

    test('keeps layout preloads in the Link header and HTML on a cache hit', async function ({page}) {
        await configureHyvaLinkPreload(page, layoutOnlyStylesCacheConfig);

        await expectCachedLayoutPreloads(page, await gotoCached(page), layoutPreloads);
    });

    test('removes preload header entries but keeps preload tags on a cache hit with the cookie', async function ({page}) {
        await configureHyvaLinkPreload(page, {...layoutOnlyStylesCacheConfig, 'system/yireo_linkpreload/use_cookie': 1});

        expect(await getCookieValue(page, 'linkpreload')).toBeUndefined();
        const response = await gotoCached(page);
        const tags = await expectCachedLayoutPreloads(page, response, layoutPreloads);
        await expect.poll(() => getCookieValue(page, 'linkpreload'), {message: 'Cookie "linkpreload"'}).toBe('1');

        await expectCookieKeepsCachedPreloads(page, response, tags);
    });

    test('does not preload the Luma scripts', async function ({page}) {
        await configureHyvaLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        const urls = entries.map(entry => entry.url);
        for (const script of ['/jquery.js', '/mage/dataPost.js', '/mage/bootstrap.js', '/requirejs/require.js']) {
            expect(urls.filter(url => url.endsWith(script)), script + ' in Link header').toEqual([]);
        }

        const tagUrls = (await getInsertedPreloadTags(page)).map(tag => tag.href);
        expect(tagUrls.filter(url => url.endsWith('/jquery.js')), 'jquery.js preload tag').toEqual([]);
        expect(await page.evaluate(() => typeof (window as any).require)).toBe('undefined');
    });

    test('only adds resources that exist', async function ({page}) {
        await configureHyvaLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        for (const entry of entries) {
            const url = toAbsoluteUrl(page, entry.url);
            const response = await page.request.get(url);
            expect(response.status(), 'Status of ' + url).toBe(200);
        }
    });

    test('inserts preload tags after the title that match the Link header', async function ({page}) {
        await configureHyvaLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        const tags = await getInsertedPreloadTags(page);
        const tagUrls = tags.map(tag => tag.href);
        for (const entry of entries) {
            expect(tagUrls, 'Preload tag for ' + entry.url).toContain(toAbsoluteUrl(page, entry.url));
        }
    });

    test('adds the Hyva stylesheet only once', async function ({page}) {
        await configureHyvaLinkPreload(page);
        const entries = await getLinkEntries(await gotoUncached(page));

        expectNoDuplicates(entries.map(entry => toAbsoluteUrl(page, entry.url)), 'Duplicate Link entries');
        const tags = await getInsertedPreloadTags(page);
        expectNoDuplicates(tags.map(tag => tag.href), 'Duplicate preload tags');
        expect(tags.filter(tag => tag.href.endsWith('/css/styles.css'))).toHaveLength(1);
    });

    test('does not preload resources that are not used', async function ({page, pageErrors, preloadWarnings}) {
        await configureHyvaLinkPreload(page);
        await gotoUncached(page);
        await page.waitForLoadState('load');
        await page.waitForTimeout(5000);

        expect(preloadWarnings).toEqual([]);
        expect(pageErrors).toEqual([]);
    });

    test('does nothing when disabled', async function ({page}) {
        await configureHyvaLinkPreload(page, {'system/yireo_linkpreload/enabled': 0});
        const response = await gotoUncached(page);

        expect(await getLinkHeader(response)).toBe('');
        expect(await getInsertedPreloadTags(page)).toEqual([]);
    });

    test('applies the maximum number of links', async function ({page}) {
        await configureHyvaLinkPreload(page, {
            'system/yireo_linkpreload/max_links': 1,
            'system/yireo_linkpreload/max_header_length': 0,
        });
        const entries = await getLinkEntries(await gotoUncached(page));

        expect(entries).toHaveLength(1);
        expect(entries[0].url).toMatch(/\/css\/styles\.css$/);
    });

    test('applies the maximum header length', async function ({page}) {
        await configureHyvaLinkPreload(page, {
            'system/yireo_linkpreload/max_links': 0,
            'system/yireo_linkpreload/max_header_length': 200,
        });
        const header = await getLinkHeader(await gotoUncached(page));

        expect(header).not.toBe('');
        expect(header.length).toBeLessThanOrEqual(200);
    });

    test('only adds the Link header on the first visit when using a cookie', async function ({page, pageErrors}) {
        await configureHyvaLinkPreload(page, {'system/yireo_linkpreload/use_cookie': 1});

        expect(await getCookieValue(page, 'linkpreload')).toBeUndefined();
        const firstResponse = await gotoUncached(page);
        expect(await getLinkHeader(firstResponse)).not.toBe('');
        const tags = await getInsertedPreloadTags(page);
        expect(tags.length).toBeGreaterThan(0);

        await expect.poll(() => getCookieValue(page, 'linkpreload'), {message: 'Cookie "linkpreload"'}).toBe('1');

        const secondResponse = await gotoUncached(page);
        expect(await getLinkHeader(secondResponse)).toBe('');
        expect(await getInsertedPreloadTags(page)).toEqual(tags);
        expect(pageErrors).toEqual([]);
    });

    test('renders the cookie script via the secure renderer', async function ({page}) {
        await configureHyvaLinkPreload(page, {'system/yireo_linkpreload/use_cookie': 1});
        const response = await gotoUncached(page);
        const allowedNonces = getCspNonces(await response.allHeaders());

        const scriptNonces = await page.locator('script').evaluateAll((scripts: HTMLScriptElement[]) => scripts
            .filter(script => (script.textContent ?? '').includes('linkpreload=1'))
            .map(script => script.nonce)
        );

        expect(scriptNonces).toHaveLength(1);

        // Magento only adds a nonce when the storefront policy does not allow 'unsafe-inline'
        if (allowedNonces.length > 0) {
            expect(scriptNonces[0], 'Nonce of the inline script').not.toBe('');
            expect(allowedNonces).toContain(scriptNonces[0]);
        }
    });

    test('does not add the cookie script when not using a cookie', async function ({page}) {
        await configureHyvaLinkPreload(page, {'system/yireo_linkpreload/use_cookie': 0});
        await gotoUncached(page);

        const scripts = await page.locator('script').evaluateAll((scripts: HTMLScriptElement[]) => scripts
            .filter(script => (script.textContent ?? '').includes('linkpreload=1')).length
        );
        expect(scripts).toBe(0);
        expect(await getCookieValue(page, 'linkpreload')).toBeUndefined();
    });

    test('does not add a Link header to JSON responses', async function ({page}) {
        await configureHyvaLinkPreload(page);
        const response = await page.request.get('/customer/section/load/?sections=cart&nocache=' + Date.now());

        expect(response.headers()['content-type']).toContain('application/json');
        expect(await getLinkHeader(response)).toBe('');
    });
});
