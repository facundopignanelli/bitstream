import { test, expect, Page } from '@playwright/test';

/**
 * The service worker follows the feed page (assets/js/bitstream-service-worker.js). Real push
 * subscriptions need a push service, so the browser's registrations are replaced by stand-ins that
 * write down what is done to them.
 */
type Setup = {
  scopes: string[];
  existing: { scope: string; script: string; subscribed?: boolean }[];
  permission?: NotificationPermission;
  saveFails?: boolean;
};

async function openWith(page: Page, setup: Setup) {
  await page.route('**/admin-ajax.php?action=bitstream_save_push_subscription', async (route) => {
    const sent = route.request().postDataJSON();
    await page.evaluate((line) => (window as any).swLog.push(line), `server ${sent.action} ${sent.endpoint}`);
    await route.fulfill({ json: { success: !setup.saveFails } });
  });
  await page.addInitScript((given: Setup) => {
    const log: string[] = ((window as any).swLog = []);
    const at = (path: string) => new URL(path, location.origin).href;
    const make = (path: string, script: string, subscribed: boolean) => {
      const subscription = (name: string) => ({
        options: { applicationServerKey: new Uint8Array([4]).buffer },
        toJSON: () => ({ endpoint: name }),
        unsubscribe: async () => true,
      });
      let current: any = subscribed ? subscription('old') : null;
      const registration: any = {
        scope: at(path),
        active: { scriptURL: at(script), state: 'activated' },
        update: async () => {},
        unregister: async () => { log.push(`unregister ${path}`); return true; },
        pushManager: {
          getSubscription: async () => current,
          subscribe: async () => { log.push(`subscribe ${path}`); return (current = subscription('new')); },
        },
      };
      return registration;
    };
    const registrations = given.existing.map((r) => make(r.scope, r.script, !!r.subscribed));
    Object.defineProperty(navigator, 'serviceWorker', {
      value: {
        getRegistrations: async () => registrations.slice(),
        register: async (script: string, options: { scope: string }) => {
          log.push(`register ${options.scope}`);
          return make(options.scope, script, false);
        },
        addEventListener: () => {},
        ready: new Promise(() => {}),
      },
    });
    Object.defineProperty(Notification, 'permission', { get: () => given.permission || 'granted' });
    let data: any;
    Object.defineProperty(window, 'bitstream_ajax', {
      get: () => data,
      set: (value) => { data = Object.assign(value, { sw_scopes: given.scopes }); },
      configurable: true,
    });
  }, setup);
  await page.goto('/bitstream/', { waitUntil: 'load' });
  await page.evaluate(() => (window as any).BitStream.serviceWorker().then(() => null));
  return page.evaluate(() => (window as any).swLog as string[]);
}

const OURS = '/?bitstream_sw=main&v=1';

test.describe('Service worker when the feed moves', () => {
  test('a device keeps its notifications: it is subscribed on the new worker before the old one goes', async ({ page }) => {
    const log = await openWith(page, { scopes: ['/notes/'], existing: [{ scope: '/bitstream/', script: OURS, subscribed: true }] });
    expect(log).toEqual(['register /notes/', 'subscribe /notes/', 'server subscribe new', 'server unsubscribe old', 'unregister /bitstream/']);
  });

  test('the old worker stays when the new subscription could not be saved', async ({ page }) => {
    const log = await openWith(page, { scopes: ['/notes/'], existing: [{ scope: '/bitstream/', script: OURS, subscribed: true }], saveFails: true });
    expect(log).toEqual(['register /notes/', 'subscribe /notes/', 'server subscribe new']);
  });

  test('an old worker without notifications is removed; other plugins\' workers are left alone', async ({ page }) => {
    const log = await openWith(page, {
      scopes: ['/notes/'],
      existing: [{ scope: '/bitstream/', script: OURS }, { scope: '/shop/', script: '/other-sw.js', subscribed: true }],
      permission: 'default',
    });
    expect(log).toEqual(['register /notes/', 'unregister /bitstream/']);
  });

  test('with the feed on the front page, another plugin\'s worker for the site is not replaced', async ({ page }) => {
    const setup = { scopes: ['/', '/notes/'], existing: [{ scope: '/', script: '/other-sw.js' }] };
    expect(await openWith(page, setup)).toEqual(['register /notes/']);
  });
});
