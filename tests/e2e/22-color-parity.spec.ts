import { test, expect } from '@playwright/test';
import * as fs from 'fs';
import * as path from 'path';
import * as vm from 'vm';

// The Colours settings preview (bitstream-colors-settings.js) re-implements BitStream_Colors'
// colour parsing and contrast choice. Both are checked against the same table: the backend
// suite checks the PHP side, this checks the browser side. No site is needed.
const table = JSON.parse(fs.readFileSync(path.join(__dirname, '../fixtures/colors.json'), 'utf8'));

function loadColorHelpers() {
  const source = fs.readFileSync(path.join(__dirname, '../../assets/js/bitstream-colors-settings.js'), 'utf8');
  const window: any = {};
  const document = { addEventListener() {} };
  vm.runInNewContext(source, { window, document });
  return window.BitStream;
}

test.describe('Colour parity (v4.0.0)', () => {
  test('the settings preview parses colours and picks text colours like the server', () => {
    const bs = loadColorHelpers();
    for (const [input, expected] of table.parse) {
      expect(bs.parseColor(input), `parseColor(${JSON.stringify(input)})`).toBe(expected);
    }
    for (const [hex, expected] of table.contrast) {
      expect(bs.contrastText(hex), `contrastText(${hex})`).toBe(expected);
    }
    for (const [hex, light, dark] of table.readable) {
      expect([bs.readableShade(hex, false), bs.readableShade(hex, true)], `readableShade(${hex})`).toEqual([light, dark]);
    }
  });
});
