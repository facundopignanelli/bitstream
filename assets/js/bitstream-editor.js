/**
 * BitStream Micro-Editor Module
 * Powers contenteditable input fields with live #hashtag and URL highlighting,
 * caret-anchored autocomplete popup, custom Undo/Redo stack, and plain-text paste sanitization.
 */
(function () {
    'use strict';

    const escapeHTML = (str) => window.BitStream.escapeHtml(str);
    // Text-node escaping, as the browser serializes it (innerHTML): formatHTML()'s result can then
    // be compared with the editor's innerHTML to skip rebuilding an unchanged text box.
    const escapeText = (str) => String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

    // Extract plain text representation from contenteditable element
    function getTextContent(editor) {
        if (!editor) return '';

        let text = '';
        function walk(node) {
            if (node.nodeType === 3) { // Text node
                text += node.nodeValue;
            } else if (node.nodeType === 1) { // Element
                const tag = node.tagName.toLowerCase();
                if (tag === 'img') {
                    text += node.getAttribute('alt') || node.getAttribute('data-emoji') || '';
                } else if (tag === 'br') {
                    if (!text.endsWith('\n')) {
                        text += '\n';
                    }
                } else if (tag === 'div' || tag === 'p') {
                    if (text.length > 0 && !text.endsWith('\n')) {
                        text += '\n';
                    }
                    node.childNodes.forEach(walk);
                } else {
                    node.childNodes.forEach(walk);
                }
            }
        }
        walk(editor);
        return text;
    }

    // Get current caret character offset inside contenteditable element
    function getCaretOffset(editor) {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) return 0;

        const range = sel.getRangeAt(0);
        const preCaretRange = range.cloneRange();
        preCaretRange.selectNodeContents(editor);
        preCaretRange.setEnd(range.endContainer, range.endOffset);

        const container = document.createElement('div');
        container.appendChild(preCaretRange.cloneContents());
        return getTextContent(container).length;
    }

    // Restore caret character offset inside contenteditable element
    function setCaretOffset(editor, targetOffset) {
        const sel = window.getSelection();
        if (!sel) return;

        let currentOffset = 0;
        let targetNode = null;
        let targetNodeOffset = 0;

        function walk(node) {
            if (targetNode) return;

            if (node.nodeType === 3) {
                const len = node.nodeValue.length;
                if (currentOffset + len >= targetOffset) {
                    targetNode = node;
                    targetNodeOffset = targetOffset - currentOffset;
                } else {
                    currentOffset += len;
                }
            } else if (node.nodeType === 1) {
                const tag = node.tagName.toLowerCase();
                if (tag === 'br') {
                    if (currentOffset === targetOffset) {
                        targetNode = node.parentNode;
                        targetNodeOffset = Array.from(node.parentNode.childNodes).indexOf(node);
                    } else {
                        currentOffset += 1;
                    }
                } else {
                    for (let child of node.childNodes) {
                        walk(child);
                        if (targetNode) break;
                    }
                }
            }
        }

        walk(editor);

        const range = document.createRange();
        if (targetNode) {
            if (targetNode.nodeType === 3) {
                range.setStart(targetNode, Math.min(targetNodeOffset, targetNode.nodeValue.length));
            } else {
                range.setStart(targetNode, targetNodeOffset);
            }
        } else {
            range.selectNodeContents(editor);
            range.collapse(false);
        }
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
    }

    // Format text into HTML with hashtag and URL highlight spans
    function formatHTML(val) {
        if (!val) return '';

        // Same pattern as BitStream_Hashtags::HASHTAG_PATTERN (PHP).
        const hashtagRegex = /(^|[^\w&])(#([A-Za-z\u00C0-\u00D6\u00D8-\u00F6\u00F8-\u024F][A-Za-z0-9_\u00C0-\u024F]*))/gu;
        const urlRegex = /(https?:\/\/[^\s<]+)/gi;

        let result = '';
        let lastIndex = 0;

        const tokens = [];

        let m;
        while ((m = hashtagRegex.exec(val)) !== null) {
            tokens.push({
                type: 'hashtag',
                start: m.index + m[1].length,
                end: m.index + m[0].length,
                text: m[2]
            });
        }

        while ((m = urlRegex.exec(val)) !== null) {
            tokens.push({
                type: 'url',
                start: m.index,
                end: m.index + m[0].length,
                text: m[1]
            });
        }

        tokens.sort((a, b) => a.start - b.start);
        const filteredTokens = [];
        let lastEnd = 0;
        tokens.forEach(tok => {
            if (tok.start >= lastEnd) {
                filteredTokens.push(tok);
                lastEnd = tok.end;
            }
        });

        lastIndex = 0;
        filteredTokens.forEach(tok => {
            if (tok.start > lastIndex) {
                result += escapeText(val.slice(lastIndex, tok.start));
            }
            if (tok.type === 'hashtag') {
                result += '<span class="bs-editor-hashtag">' + escapeText(tok.text) + '</span>';
            } else if (tok.type === 'url') {
                result += '<span class="bs-editor-url">' + escapeText(tok.text) + '</span>';
            }
            lastIndex = tok.end;
        });

        if (lastIndex < val.length) {
            result += escapeText(val.slice(lastIndex));
        }

        return result;
    }

    // Set text value into editor element
    function setTextContent(editor, text) {
        if (!editor) return;
        text = text || '';
        editor.innerHTML = formatHTML(text);
        syncHiddenInput(editor);
    }

    // Synchronize editor text content to paired hidden form input field
    function syncHiddenInput(editor, text) {
        const id = editor.id;
        if (!id) return;
        const hiddenInput = document.getElementById(id + '-value');
        if (hiddenInput) {
            hiddenInput.value = typeof text === 'string' ? text : getTextContent(editor);
            hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    // Insert text at current caret position
    function insertAtCaret(editor, text) {
        if (!editor) return;
        editor.focus();

        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            range.deleteContents();

            const textNode = document.createTextNode(text);
            range.insertNode(textNode);

            range.setStartAfter(textNode);
            range.setEndAfter(textNode);
            sel.removeAllRanges();
            sel.addRange(range);
        } else {
            editor.innerHTML += escapeHTML(text);
        }

        editor.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // Autocomplete popup manager
    let popupEl = null;
    let activeEditor = null;
    let selectedIndex = 0;
    let tagMatches = [];
    let queryStartOffset = 0;

    function closeAutocomplete() {
        if (popupEl && popupEl.parentNode) {
            popupEl.parentNode.removeChild(popupEl);
        }
        popupEl = null;
        activeEditor = null;
        tagMatches = [];
    }

    function checkAutocomplete(editor) {
        const text = getTextContent(editor);
        const caretPos = getCaretOffset(editor);
        const textBeforeCaret = text.substring(0, caretPos);

        const hashIndex = textBeforeCaret.lastIndexOf('#');
        if (hashIndex !== -1) {
            const tagText = textBeforeCaret.substring(hashIndex + 1);
            const charBeforeHash = hashIndex === 0 ? ' ' : textBeforeCaret[hashIndex - 1];

            const isWordBoundary = hashIndex === 0 || !/[\w&]/.test(charBeforeHash);
            const hasSpaceInTag = /\s/.test(tagText);
            const isValidTag = /^[A-Za-z0-9_\u00C0-\u024F]*$/u.test(tagText);

            if (isWordBoundary && !hasSpaceInTag && isValidTag) {
                queryStartOffset = hashIndex;
                openAutocomplete(editor, tagText);
                return;
            }
        }
        closeAutocomplete();
    }

    function openAutocomplete(editor, query) {
        activeEditor = editor;

        // The site's most used hashtags (bitstream_ajax.hashtags), most used first.
        const allTags = Object.entries((window.bitstream_ajax && bitstream_ajax.hashtags) || {})
            .map(([tag, count]) => ({ tag, count: parseInt(count, 10) }))
            .sort((a, b) => b.count - a.count);

        let filtered = [];
        if (!query) {
            filtered = allTags.slice(0, 5);
        } else {
            const q = query.toLowerCase();
            filtered = allTags.filter(t => t.tag.toLowerCase().includes(q));
        }

        if (filtered.length === 0) {
            closeAutocomplete();
            return;
        }

        tagMatches = filtered;
        if (selectedIndex >= tagMatches.length) {
            selectedIndex = 0;
        }

        renderAutocompletePopup(editor);
    }

    function renderAutocompletePopup(editor) {
        if (!popupEl) {
            popupEl = document.createElement('div');
            popupEl.className = 'bs-editor-autocomplete-popup';

            popupEl.addEventListener('mousedown', (e) => { e.preventDefault(); });
            popupEl.addEventListener('click', (e) => {
                const item = e.target.closest('.bs-editor-autocomplete-item');
                if (item) {
                    selectTag(item.dataset.tag);
                }
            });

            document.body.appendChild(popupEl);
        }

        popupEl.innerHTML = tagMatches.map((m, idx) => `
            <div class="bs-editor-autocomplete-item${idx === selectedIndex ? ' is-active' : ''}" data-tag="${escapeHTML(m.tag)}">
                <span class="bs-tag-name">#${escapeHTML(m.tag)}</span>
                <span class="bs-tag-count">${m.count}</span>
            </div>
        `).join('');

        // Anchor popup under caret
        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            const range = sel.getRangeAt(0);
            const rect = range.getBoundingClientRect();
            const popupW = 200;
            // A collapsed caret in an empty line has no rect: anchor near the editor's bottom instead.
            const editorRect = editor.getBoundingClientRect();
            const anchor = (rect.width !== 0 || rect.height !== 0) ? rect
                : { left: editorRect.left + 16, right: editorRect.left + 16, top: editorRect.bottom - 34, bottom: editorRect.bottom - 34 };
            // Height 0: the list always opens below the caret, as before.
            const pos = window.BitStream.placePopup(anchor, popupW, 0, { align: 'start', gap: 4 });
            popupEl.style.top = (anchor.bottom + 4 + window.scrollY) + 'px';
            popupEl.style.left = (pos.left + window.scrollX) + 'px';
        }
    }

    function selectTag(tag) {
        if (!activeEditor) return;
        const targetEditor = activeEditor;

        const text = getTextContent(targetEditor);
        const caretPos = getCaretOffset(targetEditor);

        const before = text.substring(0, queryStartOffset);
        const after = text.substring(caretPos);
        const insertion = '#' + tag + ' ';

        const newText = before + insertion + after;
        const newCaretPos = queryStartOffset + insertion.length;

        setTextContent(targetEditor, newText);
        setCaretOffset(targetEditor, newCaretPos);

        closeAutocomplete();
        if (targetEditor && typeof targetEditor.focus === 'function') {
            targetEditor.focus();
        }
    }

    // Attach contenteditable controller to element
    function init(editor) {
        if (!editor || editor._bsEditorInitialized) return;

        editor._bsEditorInitialized = true;

        // Emoji in the bundled font while typing. It goes in front of the theme's font and only has
        // emoji (see BitStream_Plugin::emoji_font_css()), so the text stays plain text: wrapping
        // emoji in elements as in bits would get in the way of the caret and of phone keyboards.
        editor.style.fontFamily = '"BitStream Twemoji Text", ' + getComputedStyle(editor).fontFamily;
        // Fetched once the page has loaded, to be ready for the first emoji.
        const loadEmojiFont = () => {
            document.fonts.load('1em "BitStream Twemoji Text"', '😀').catch(() => {});
        };
        if (document.readyState === 'complete') loadEmojiFont();
        else window.addEventListener('load', loadEmojiFont, { once: true });

        // Undo / Redo Stack Manager
        const undoStack = [];
        const redoStack = [];
        let lastText = getTextContent(editor);
        let saveTimeout = null;

        function saveSnapshot() {
            const currentText = getTextContent(editor);
            if (currentText === lastText) return;

            const caretPos = getCaretOffset(editor);
            undoStack.push({ text: lastText, caretPos: caretPos });
            if (undoStack.length > 100) undoStack.shift();
            redoStack.length = 0;
            lastText = currentText;
        }

        function scheduleSaveSnapshot() {
            clearTimeout(saveTimeout);
            saveTimeout = setTimeout(() => saveSnapshot(), 300);
        }

        function performUndo() {
            if (undoStack.length === 0) return;
            saveSnapshot();
            const state = undoStack.pop();
            redoStack.push({ text: getTextContent(editor), caretPos: getCaretOffset(editor) });
            lastText = state.text;
            setTextContent(editor, state.text);
            setCaretOffset(editor, state.caretPos);
        }

        function performRedo() {
            if (redoStack.length === 0) return;
            const state = redoStack.pop();
            undoStack.push({ text: getTextContent(editor), caretPos: getCaretOffset(editor) });
            lastText = state.text;
            setTextContent(editor, state.text);
            setCaretOffset(editor, state.caretPos);
        }

        function handleKeyDown(e) {
            // Ctrl+Z / Cmd+Z (Undo) & Ctrl+Y / Cmd+Shift+Z (Redo)
            if ((e.ctrlKey || e.metaKey) && (e.key === 'z' || e.key === 'Z')) {
                if (e.shiftKey) {
                    e.preventDefault();
                    performRedo();
                } else {
                    e.preventDefault();
                    performUndo();
                }
                return;
            }
            if ((e.ctrlKey || e.metaKey) && (e.key === 'y' || e.key === 'Y')) {
                e.preventDefault();
                performRedo();
                return;
            }

            if (e.key === ' ' || e.key === 'Enter') {
                saveSnapshot();
            } else {
                scheduleSaveSnapshot();
            }

            if (!popupEl || tagMatches.length === 0) return;

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                selectedIndex = (selectedIndex + 1) % tagMatches.length;
                renderAutocompletePopup(editor);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                selectedIndex = (selectedIndex - 1 + tagMatches.length) % tagMatches.length;
                renderAutocompletePopup(editor);
            } else if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                selectTag(tagMatches[selectedIndex].tag);
            } else if (e.key === 'Escape') {
                window.BitStream.takeKey(e); // closes the suggestions only, not the composer screen
                closeAutocomplete();
            }
        }

        // 1. Form input sync & live highlight
        let isComposing = false;
        editor.addEventListener('compositionstart', () => { isComposing = true; });
        editor.addEventListener('compositionend', () => {
            isComposing = false;
            triggerHighlight();
        });

        function triggerHighlight() {
            if (isComposing) return;

            const text = getTextContent(editor);
            const html = formatHTML(text);

            // Most keystrokes change no highlight: the DOM is then left alone (no rebuild, and the
            // caret stays where the browser put it).
            if (editor.innerHTML !== html) {
                const caretPos = getCaretOffset(editor);
                editor.innerHTML = html;
                setCaretOffset(editor, caretPos);
            }

            syncHiddenInput(editor, text);
            checkAutocomplete(editor);

            if (window.BitStream.isMobileLayout()) {
                window.BitStream.UI.bsMobileAutoResize(editor);
            }
        }

        editor.addEventListener('input', triggerHighlight);
        editor.addEventListener('keydown', handleKeyDown);

        editor.addEventListener('blur', () => {
            setTimeout(closeAutocomplete, 150);
            syncHiddenInput(editor);
        });

        // 2. Paste Sanitizer & Image Clipboard Handler
        editor.addEventListener('paste', function (e) {
            const clipboardData = e.clipboardData || window.clipboardData;
            if (!clipboardData) return;

            const mediaFiles = getClipboardMedia(clipboardData);

            if (mediaFiles.length > 0) {
                e.preventDefault();
                const text = clipboardData.getData('text/plain');
                if (text && !text.startsWith('data:image/') && !text.startsWith('blob:')) {
                    insertAtCaret(editor, text);
                }
                const customEvent = new CustomEvent('bitstream:paste-media', {
                    bubbles: true,
                    cancelable: true,
                    detail: { files: mediaFiles, editor: editor }
                });
                editor.dispatchEvent(customEvent);
                return;
            }

            e.preventDefault();
            const text = clipboardData.getData('text/plain');
            insertAtCaret(editor, text);
        });

        // 3. Drop Sanitizer
        editor.addEventListener('drop', function (e) {
            e.preventDefault();
            const text = e.dataTransfer.getData('text/plain');
            if (text) {
                insertAtCaret(editor, text);
            }
        });

        // Clean any residual <img> nodes and format editor DOM
        const initialText = getTextContent(editor);
        editor.innerHTML = formatHTML(initialText);
        syncHiddenInput(editor);
    }

    // Images and videos on the clipboard (files first; some browsers only list them as items).
    function getClipboardMedia(clipboardData) {
        const isMedia = (type) => !!type && (type.startsWith('image/') || type.startsWith('video/'));
        const files = Array.from((clipboardData && clipboardData.files) || []).filter(f => isMedia(f.type));
        if (files.length > 0) return files;
        return Array.from((clipboardData && clipboardData.items) || [])
            .filter(item => isMedia(item.type))
            .map(item => item.getAsFile())
            .filter(Boolean);
    }

    function getEditorValue(el) {
        if (!el) return '';
        if (el.hasAttribute && (el.hasAttribute('contenteditable') || el.getAttribute('role') === 'textbox')) {
            return getTextContent(el);
        }
        if ('value' in el && typeof el.value === 'string') {
            return el.value;
        }
        return getTextContent(el);
    }

    function setEditorValue(el, val) {
        if (!el) return;
        if (el.hasAttribute && (el.hasAttribute('contenteditable') || el.getAttribute('role') === 'textbox')) {
            setTextContent(el, val || '');
        } else if ('value' in el) {
            el.value = val || '';
        } else {
            setTextContent(el, val || '');
        }
    }

    window.BitStream = window.BitStream || {};
    window.BitStream.Editor = {
        init: init,
        insertAtCaret: insertAtCaret,
        getEditorValue: getEditorValue,
        setEditorValue: setEditorValue,
        getClipboardMedia: getClipboardMedia
    };
})();
