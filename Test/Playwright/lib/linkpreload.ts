import {test as baseTest, expect, Page, Response, APIResponse} from '@playwright/test';

export const HYVA_THEME = 'Hyva/default-csp';

export const LUMA_THEME = 'Magento/luma';

export const builtInCacheConfig = {'system/full_page_cache/caching_application': 1};

export const defaultConfig = {
    'system/yireo_linkpreload/enabled': 1,
    'system/yireo_linkpreload/use_cookie': 0,
    'system/yireo_linkpreload/skip_images': 1,
    'system/yireo_linkpreload/max_links': 30,
    'system/yireo_linkpreload/max_header_length': 4096,
    'dev/css/use_css_critical_path': 0,
};

export type LinkEntry = {
    url: string;
    params: Record<string, string>;
};

const token = () => process.env.TEST_TOKEN;

/**
 * Configure the store via the Loki_FunctionalTests endpoint, merging `defaultConfig` underneath `config`
 *
 * The endpoint falls back to Magento/luma when no theme is given, so the theme is passed with every call.
 */
export async function configureLinkPreload(page: Page, config: Record<string, any> = {}, theme: string = LUMA_THEME) {
    const response = await page.request.post('/loki_functional_tests/index/configure?token=' + token(), {
        form: {
            config: JSON.stringify({theme, config: {...defaultConfig, ...config}}),
        },
    });

    const body = await response.text();
    let data: any;
    try {
        data = JSON.parse(body);
    } catch (error) {
        throw new Error(`Configure endpoint returned no JSON (status ${response.status()}): ${body.slice(0, 500)}`);
    }

    if (data.error) {
        throw new Error('Configure error: ' + data.error);
    }

    const themeErrors: string[] = data.result?.theme?.errors ?? [];
    baseTest.skip(themeErrors.some(error => error.includes('not found')), `Theme "${theme}" is not installed`);
    expect(themeErrors, 'Configure theme errors').toEqual([]);
}

export async function configureHyvaLinkPreload(page: Page, config: Record<string, any> = {}) {
    await configureLinkPreload(page, config, HYVA_THEME);
}

/**
 * Open a URL with a unique parameter, so the full page cache is bypassed
 */
export async function gotoUncached(page: Page, path: string = '/'): Promise<Response> {
    const separator = path.includes('?') ? '&' : '?';
    const response = await page.goto(path + separator + 'nocache=' + Date.now() + Math.random());
    expect(response, 'Response of ' + path).not.toBeNull();
    expect(response!.status(), 'Status of ' + path).toBe(200);

    return response!;
}

async function expectCacheHit(response: Response | null, warmExpires: string | null): Promise<Response> {
    expect(response, 'Response for the cached navigation').not.toBeNull();
    expect(response!.status(), 'Status of the cached navigation').toBe(200);
    const cacheDebug = await response!.headerValue('x-magento-cache-debug');
    const expires = await response!.headerValue('expires');
    const isHit = cacheDebug === 'HIT' || (cacheDebug === null && !!warmExpires && expires === warmExpires);
    baseTest.skip(!isHit, 'Full page cache is not enabled (bin/magento cache:enable full_page)');

    return response!;
}

export async function gotoCached(page: Page, path: string = '/'): Promise<Response> {
    const warmResponse = await page.request.get(path);
    expect(warmResponse.status(), 'Status of the cache warm-up request').toBe(200);
    await page.waitForTimeout(1100);

    return expectCacheHit(await page.goto(path), warmResponse.headers()['expires'] ?? null);
}

export async function getLinkHeader(response: Response | APIResponse): Promise<string> {
    const headers = 'allHeaders' in response ? await response.allHeaders() : response.headers();

    return headers['link'] ?? '';
}

/**
 * Parse a Link header into its entries
 */
export function parseLinkHeader(value: string): LinkEntry[] {
    const entries: LinkEntry[] = [];
    for (const match of value.matchAll(/<([^>]*)>((?:\s*;\s*[^;,]+)*)/g)) {
        const params: Record<string, string> = {};
        for (const param of match[2].split(';')) {
            const [name, paramValue] = param.split('=').map(part => part.trim());
            if (name) {
                params[name] = (paramValue ?? '').replace(/^"|"$/g, '');
            }
        }

        entries.push({url: match[1], params});
    }

    return entries;
}

export async function getLinkEntries(response: Response | APIResponse): Promise<LinkEntry[]> {
    return parseLinkHeader(await getLinkHeader(response));
}

/**
 * Assert that every entry is a valid preload entry, as added by Yireo_LinkPreload
 */
export function expectValidPreloadEntries(entries: LinkEntry[]) {
    expect(entries.length, 'Number of Link entries').toBeGreaterThan(0);
    for (const entry of entries) {
        expect(entry.url, 'URL of Link entry').not.toBe('');
        expect(entry.params.rel, `rel of ${entry.url}`).toBe('preload');
        expect(['style', 'script', 'font', 'image'], `as of ${entry.url}`).toContain(entry.params.as);
        if (entry.params.crossorigin !== undefined) {
            expect(['anonymous', 'use-credentials'], `crossorigin of ${entry.url}`).toContain(entry.params.crossorigin);
        }
        if (entry.params.as === 'font') {
            expect(entry.params.crossorigin, `crossorigin of font ${entry.url}`).toBeDefined();
        }
    }
}

export function toAbsoluteUrl(page: Page, url: string): string {
    return new URL(url.replace(/%2C/g, ',').replace(/%3B/g, ';'), page.url()).toString();
}

export type PreloadTag = {href: string, as: string, crossorigin: string | null, media: string | null};

/**
 * Return the preload tags that directly follow the title, which is where Yireo_LinkPreload inserts them
 */
export async function getInsertedPreloadTags(page: Page): Promise<PreloadTag[]> {
    return page.evaluate(() => {
        const tags: {href: string, as: string, crossorigin: string | null, media: string | null}[] = [];
        let element = document.head.querySelector('title')?.nextElementSibling ?? null;
        while (element && element.matches('link[rel="preload"]')) {
            const link = element as HTMLLinkElement;
            tags.push({
                href: link.href,
                as: link.getAttribute('as') ?? '',
                crossorigin: link.getAttribute('crossorigin'),
                media: link.getAttribute('media'),
            });
            element = element.nextElementSibling;
        }

        return tags;
    });
}

export async function expectCachedLayoutPreloads(
    page: Page, response: Response, layoutPreloads: Record<string, string>,
): Promise<PreloadTag[]> {
    expect(await response.headerValue('x-yireo-linkpreload')).toBeNull();
    const entries = await getLinkEntries(response);
    const tags = await getInsertedPreloadTags(page);

    for (const [suffix, as] of Object.entries(layoutPreloads)) {
        const layoutEntries = entries.filter(entry => entry.url.endsWith(suffix));
        expect(layoutEntries, 'Link header entries for ' + suffix).toHaveLength(1);
        const entry = layoutEntries[0];
        expect(entry.params).toMatchObject({rel: 'preload', as});
        expect(tags).toContainEqual(expect.objectContaining({href: toAbsoluteUrl(page, entry.url), as}));
    }

    const documentTagUrls = await page.locator('link[rel="preload"]').evaluateAll(
        (links: HTMLLinkElement[]) => links.map(link => link.href),
    );
    for (const {href} of tags) {
        expect(documentTagUrls.filter(url => url === href), 'Preload tags for ' + href).toHaveLength(1);
    }

    return tags;
}

export async function expectCookieKeepsCachedPreloads(page: Page, response: Response, tags: PreloadTag[]) {
    const cachedExpires = await response.headerValue('expires');
    const cachedResponse = await expectCacheHit(await page.reload(), cachedExpires);
    expect(await cachedResponse.headerValue('x-yireo-linkpreload')).toBeNull();
    const preloadUrls = tags.map(tag => tag.href);
    const remainingEntries = await getLinkEntries(cachedResponse);
    expect(remainingEntries.filter(entry => entry.params.rel === 'preload'
        && preloadUrls.includes(toAbsoluteUrl(page, entry.url)))).toEqual([]);
    expect(await getInsertedPreloadTags(page)).toEqual(tags);
}

export function expectNoDuplicates(values: string[], message: string) {
    const duplicates = values.filter((value, index) => values.indexOf(value) !== index);
    expect(duplicates, message).toEqual([]);
}

export async function getCookieValue(page: Page, name: string): Promise<string | undefined> {
    const cookies = await page.context().cookies();

    return cookies.find(cookie => cookie.name === name)?.value;
}

/**
 * Return the nonces that are allowed by the CSP headers
 */
export function getCspNonces(headers: Record<string, string>): string[] {
    const policy = [
        headers['content-security-policy'] ?? '',
        headers['content-security-policy-report-only'] ?? '',
    ].join(';');

    return [...policy.matchAll(/'nonce-([^']+)'/g)].map(match => match[1]);
}

export const test = baseTest.extend<{ pageErrors: string[], preloadWarnings: string[] }>({
    pageErrors: async ({page}, use) => {
        const pageErrors: string[] = [];
        page.on('pageerror', error => pageErrors.push(error.message));
        page.on('console', message => {
            if (message.type() === 'error' && message.text().includes('Content Security Policy')) {
                pageErrors.push(message.text());
            }
        });
        await use(pageErrors);
    },
    preloadWarnings: async ({page}, use) => {
        const preloadWarnings: string[] = [];
        page.on('console', message => {
            const text = message.text();
            if (text.includes('preloaded using link preload but not used')
                || (text.includes('preload for') && text.includes('is found, but is not used'))) {
                preloadWarnings.push(text);
            }
        });
        await use(preloadWarnings);
    },
});

export {expect} from '@playwright/test';
