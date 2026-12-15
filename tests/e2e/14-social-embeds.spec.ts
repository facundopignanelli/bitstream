import { test, expect, Page } from '@playwright/test';

// Social embed cards (includes/embeds/): providers, click-to-load players, fallbacks and
// BitStream-to-BitStream rebits. Uses live public APIs, like the other rebit tests.

async function attachRebit(page: Page, url: string) {
  await page.locator('[data-composer-popover-trigger="rebit"]').click();
  await page.locator('#bitstream-composer-rebit-popover-input').fill(url);
  await page.locator('#bitstream-composer-rebit-popover-fetch').click();
  const preview = page.locator('.bitstream-composer-preview-rebit');
  await expect(preview).toBeVisible({ timeout: 20000 });
  return preview;
}

async function publish(page: Page, text: string) {
  const editor = page.locator('#bitstream-quick-bit-content');
  await editor.click();
  await page.keyboard.type(text);
  await page.locator('.bitstream-composer-submit').click();
  await page.waitForURL(/.*highlight_bit=.*/, { timeout: 20000 });
  const card = page.locator('.bit-card', { hasText: text }).first();
  await expect(card).toBeVisible({ timeout: 10000 });
  return card;
}

async function remove(page: Page, card: ReturnType<Page['locator']>) {
  const del = card.locator('.bit-delete-post');
  if (await del.isVisible()) {
    page.once('dialog', (d) => d.accept());
    await del.click();
    await expect(card).toBeHidden({ timeout: 10000 });
  }
}

test.describe('Social embeds', () => {
  test.beforeEach(async ({ page }) => {
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
  });

  test('YouTube preview is click-to-load with the privacy-enhanced player', async ({ page }) => {
    const preview = await attachRebit(page, 'https://www.youtube.com/watch?v=dQw4w9WgXcQ');
    const player = preview.locator('.bs-embed--youtube .bs-embed-player');
    await expect(player).toBeVisible({ timeout: 15000 });
    await expect(player.locator('iframe')).toHaveCount(0);
    await expect(preview.locator('.bit-rebit-label')).toBeVisible();

    await player.locator('.bs-embed-player-start').click();
    const iframe = player.locator('iframe');
    await expect(iframe).toHaveCount(1);
    await expect(iframe).toHaveAttribute('src', /^https:\/\/www\.youtube-nocookie\.com\/embed\/dQw4w9WgXcQ/);
  });

  test('publishes a Mastodon rebit and renders the post card on the timeline', async ({ page }) => {
    await attachRebit(page, 'https://mastodon.social/@Mastodon/117746010667745733');
    const card = await publish(page, `Mastodon embed ${Date.now()}`);
    const embed = card.locator('.bs-embed--mastodon');
    await expect(embed).toBeVisible();
    await expect(embed.locator('.bs-embed-handle')).toHaveText('@Mastodon@mastodon.social');
    await expect(embed.locator('.bs-embed-text')).toContainText('plushies');
    await expect(embed.locator('.bs-embed-media-item img')).toHaveCount(1);
    // No engagement counts on cards
    await expect(embed).not.toContainText(/boosts|favourites|likes/i);
    await remove(page, card);
  });

  test('rebitting a bit from this site shows it like a quote', async ({ page }) => {
    const original = await publish(page, `Original bit ${Date.now()}`);
    const id = (await original.getAttribute('id'))!.replace('bit-', '');

    // The public bit API exposes published bits for other BitStream sites
    const api = await page.request.get(`/wp-json/bitstream/v1/bits/${id}`);
    expect(api.ok()).toBe(true);
    const data = await api.json();
    expect(data.id).toBe(Number(id));
    expect(data.html).toContain('Original bit');

    await page.goto(`/bitstream/?highlight_bit=${id}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('link[rel="alternate"][type="application/vnd.bitstream.bit+json"]')).toHaveAttribute('href', new RegExp(`/bitstream/v1/bits/${id}$`));

    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#bitstream-quick-bit-content', { state: 'visible' });
    const preview = await attachRebit(page, new URL(`/bitstream/?highlight_bit=${id}`, page.url()).toString());
    await expect(preview.locator('.bs-embed-local #bit-quoted-' + id)).toBeVisible({ timeout: 15000 });
    await expect(preview.locator('.bit-rebit-label')).toContainText('shared a bit');
    await expect(preview.locator('.bit-rebit-label img.bs-embed-logo')).toHaveAttribute('src', /assets\/images\/bitstream(-nightly)?\.svg/);

    const rebit = await publish(page, `Rebit of a bit ${Date.now()}`);
    await expect(rebit.locator('.bs-embed-local #bit-quoted-' + id)).toBeVisible();
    await remove(page, rebit);
    await page.goto('/bitstream/', { waitUntil: 'domcontentloaded' });
    await remove(page, page.locator('#bit-' + id));
  });

  test('rebitting a blog post from this site shows an article card', async ({ page }) => {
    const posts = await (await page.request.get('/wp-json/wp/v2/posts?per_page=1&_fields=id,link,title')).json();
    test.skip(!posts.length, 'No published blog posts on this site');
    const post = posts[0];

    const preview = await attachRebit(page, post.link);
    const article = preview.locator('.bs-embed--article');
    await expect(article).toBeVisible({ timeout: 15000 });
    await expect(preview.locator('.bit-rebit-label')).toContainText('shared a blog post');
    await expect(article.locator('.bs-embed-article')).toHaveAttribute('href', post.link);
    await expect(article.locator('.bs-embed-article-title')).not.toBeEmpty();

    const card = await publish(page, `Blog post rebit ${Date.now()}`);
    await expect(card.locator('.bs-embed--article .bs-embed-article-title')).toBeVisible();
    await remove(page, card);
  });

  test('WordPress blog posts elsewhere get an article card; broken covers are removed', async ({ page }) => {
    await page.route(/wordpress\.org\/news\/files\/|i0\.wp\.com/, (route) => route.abort());
    const preview = await attachRebit(page, 'https://wordpress.org/news/2024/11/wordpress-6-7-rollins/');
    const article = preview.locator('.bs-embed--article');
    await expect(article).toBeVisible({ timeout: 20000 });
    await expect(preview.locator('.bit-rebit-label')).toContainText('shared a blog post');
    await expect(article.locator('.bs-embed-article-title')).toContainText('WordPress 6.7');
    await expect(article.locator('.bs-embed-article-site-name')).toHaveText('WordPress News');
    await expect(article.locator('.bs-embed-article-author')).toHaveText('Matt Mullenweg');
    await expect(article.locator('.bs-embed-article-cover')).toHaveCount(0, { timeout: 10000 });
  });

  test('broken hotlinked avatars fall back to an initial', async ({ page }) => {
    await page.route(/files\.mastodon\.social\/accounts\/avatars/, (route) => route.abort());
    await attachRebit(page, 'https://mastodon.social/@Mastodon/117746010667745733');
    const embed = page.locator('.bitstream-composer-preview-rebit .bs-embed--mastodon');
    await expect(embed).toBeVisible({ timeout: 15000 });
    await expect(embed.locator('.bs-embed-avatar--initial')).toHaveText('M', { timeout: 10000 });
  });
});
