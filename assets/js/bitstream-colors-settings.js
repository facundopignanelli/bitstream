/**
 * Settings → Personalisation → Colours (markup: BitStream_Colors::render_settings_section()).
 * Keeps the round native colour picker and the hex/RGB text field in sync, selects "Custom" when either is
 * used, validates the text field, keeps the text and icon shades' samples and automatic values up to date,
 * and updates the Appearance hint. Uses delegation so it works wherever the
 * settings panel is rendered (feed modal, mobile screen, [bitstream_settings] page).
 */
(function () {
    'use strict';

    // '#2c6e49', '2c6e49', '#abc', 'rgb(44, 110, 73)', 'rgb(44 110 73)', '44, 110, 73' → '#2c6e49' (or '' if unreadable)
    function parseColor(value) {
        var v = String(value || '').trim().toLowerCase();
        var m = v.match(/^#?([0-9a-f]{3}|[0-9a-f]{6})$/);
        if (m) {
            var h = m[1];
            if (h.length === 3) {
                h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
            }
            return '#' + h;
        }
        m = v.match(/^(?:rgba?\(\s*)?(\d{1,3})[\s,]+(\d{1,3})[\s,]+(\d{1,3})(?:[\s,\/]+[\d.%]+)?\s*\)?$/);
        if (m) {
            var parts = [m[1], m[2], m[3]].map(function (n) { return Number(n); });
            if (parts.some(function (n) { return n > 255; })) {
                return '';
            }
            return '#' + parts.map(function (n) { return ('0' + n.toString(16)).slice(-2); }).join('');
        }
        return '';
    }

    function luminance(hex) {
        var c = [1, 3, 5].map(function (i) {
            var x = parseInt(hex.substr(i, 2), 16) / 255;
            return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    }

    function contrastText(hex) {
        var lum = luminance(hex);
        return (1.05 / (lum + 0.05)) >= ((lum + 0.05) / 0.0555) ? '#fff' : '#111';
    }

    function mix(a, b, t) {
        return '#' + [1, 3, 5].map(function (i) {
            var n = Math.round(parseInt(a.substr(i, 2), 16) * t + parseInt(b.substr(i, 2), 16) * (1 - t));
            return ('0' + n.toString(16)).slice(-2);
        }).join('');
    }

    // Same rule as BitStream_Colors::readable_shade().
    function readableShade(hex, dark) {
        var surface = dark ? '#1c1c1e' : '#ffffff';
        var backgrounds = [surface, dark ? '#2c2c2e' : '#f1f5f9', mix(hex, surface, 0.15)].map(luminance);
        for (var percent = 100; percent > 0; percent -= 2) {
            var shade = mix(hex, dark ? '#ffffff' : '#000000', percent / 100);
            var lum = luminance(shade);
            if (backgrounds.every(function (bg) { return (Math.max(lum, bg) + 0.05) / (Math.min(lum, bg) + 0.05) >= 4.5; })) {
                return shade;
            }
        }
        return dark ? '#ffffff' : '#000000';
    }

    // Shows a shade's colour: the one entered, or the automatic one.
    function syncShade(row) {
        var field = row.querySelector('input[type="text"]');
        var hex = parseColor(field.value) || (field.value.trim() === '' ? row.getAttribute('data-auto') : '');
        if (hex) {
            row.style.setProperty('--swatch', hex);
            row.querySelector('.bitstream-text-shade-picker').value = hex;
        }
        if (parseColor(field.value) || field.value.trim() === '') {
            field.removeAttribute('aria-invalid');
        } else {
            field.setAttribute('aria-invalid', 'true');
        }
    }

    // The automatic shades follow the accent picked in the form, before it is saved.
    function syncAutoShades(form) {
        var checked = form.querySelector('input[name="bitstream_accent_source"]:checked');
        var dot = checked && checked.parentElement.querySelector('.bitstream-swatch-dot');
        var accent = dot && parseColor(dot.style.getPropertyValue('--swatch'));
        if (!accent) {
            return;
        }
        form.querySelectorAll('.bitstream-text-shade[data-secondary="0"]').forEach(function (row) {
            var auto = readableShade(accent, row.getAttribute('data-dark') === '1');
            row.setAttribute('data-auto', auto);
            row.querySelector('input[type="text"]').placeholder = 'Auto ' + auto.toUpperCase();
            syncShade(row);
        });
    }

    function parts(el) {
        var form = el.closest('.bitstream-colors-form');
        if (!form) {
            return null;
        }
        return {
            form: form,
            box: form.querySelector('.bitstream-custom-color'),
            radio: form.querySelector('input[name="bitstream_accent_source"][value="custom"]'),
            picker: form.querySelector('.bitstream-custom-color-picker'),
            text: form.querySelector('input[name="bitstream_accent_color"]'),
            dot: form.querySelector('.bitstream-swatch-custom .bitstream-swatch-dot')
        };
    }

    function selectCustom(p) {
        if (p.radio && !p.radio.checked) {
            p.radio.checked = true;
        }
        syncSelected(p);
    }

    function syncSelected(p) {
        if (p.box && p.radio) {
            p.box.classList.toggle('is-selected', p.radio.checked);
        }
        syncAutoShades(p.form);
    }

    function applyColor(p, hex) {
        if (p.dot) {
            p.dot.style.setProperty('--swatch', hex);
            p.dot.style.setProperty('--swatch-check', contrastText(hex));
        }
        if (p.picker) {
            p.picker.value = hex;
        }
    }

    function setValidity(p, ok) {
        if (!p.text) {
            return;
        }
        if (ok) {
            p.text.removeAttribute('aria-invalid');
        } else {
            p.text.setAttribute('aria-invalid', 'true');
        }
    }

    document.addEventListener('input', function (e) {
        var t = e.target;
        var row = t.closest && t.closest('.bitstream-text-shade');
        if (row) {
            if (t.classList.contains('bitstream-text-shade-picker')) {
                row.querySelector('input[type="text"]').value = t.value.toUpperCase();
            }
            syncShade(row);
        } else if (t.classList && t.classList.contains('bitstream-custom-color-picker')) {
            var p = parts(t);
            if (!p) { return; }
            applyColor(p, t.value);
            if (p.text) { p.text.value = t.value.toUpperCase(); }
            setValidity(p, true);
            selectCustom(p);
        } else if (t.name === 'bitstream_accent_color' && t.closest('.bitstream-colors-form')) {
            var q = parts(t);
            var hex = parseColor(t.value);
            if (hex) { applyColor(q, hex); }
            setValidity(q, !!hex || t.value.trim() === '');
            selectCustom(q);
        }
    });

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.name === 'bitstream_accent_source') {
            var p = parts(t);
            if (p) { syncSelected(p); }
        } else if ((t.name === 'bitstream_accent_color' && t.closest('.bitstream-colors-form')) || (t.type === 'text' && t.closest('.bitstream-text-shade'))) {
            // Normalise to #RRGGBB once the field is left.
            var hex = parseColor(t.value);
            if (hex) { t.value = hex.toUpperCase(); }
        } else if (t.name === 'bitstream_color_scheme') {
            var form = t.closest('.bitstream-colors-form');
            var hint = form && form.querySelector('.bitstream-scheme-hint');
            var option = t.closest('.bitstream-segmented-option');
            if (hint && option) { hint.textContent = option.getAttribute('data-hint') || ''; }
        }
    });

    // Opening the native picker from the custom swatch also selects "Custom".
    document.addEventListener('click', function (e) {
        var picker = e.target.closest && e.target.closest('.bitstream-custom-color-picker');
        if (picker) {
            var p = parts(picker);
            if (p) { selectCustom(p); }
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.classList || !form.classList.contains('bitstream-colors-form')) {
            return;
        }
        var p = parts(form.querySelector('.bitstream-custom-color') || form);
        if (p && p.radio && p.radio.checked && p.text && !parseColor(p.text.value)) {
            e.preventDefault();
            setValidity(p, false);
            p.text.focus();
            return;
        }
        var badShade = form.querySelector('.bitstream-text-shade input[aria-invalid="true"]');
        if (badShade) {
            e.preventDefault();
            badShade.closest('details').open = true;
            badShade.focus();
        }
    });

    window.BitStream = window.BitStream || {};
    window.BitStream.parseColor = parseColor;
    window.BitStream.contrastText = contrastText;
    window.BitStream.readableShade = readableShade;
})();
