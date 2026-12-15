(function(){
    const {registerBlockType,createBlock} = wp.blocks;
    const {dispatch,select,useSelect} = wp.data;
    const {InspectorControls,useBlockProps} = wp.blockEditor||wp.editor;
    const {PanelBody,TextControl,Placeholder,Spinner} = wp.components;
    const {useState,useEffect} = wp.element;
    
    registerBlockType('bitstream/rebit-url',{
        apiVersion:3,
        title:'ReBit URL',
        icon:'admin-links',
        category:'widgets',
        attributes:{
            bitstream_rebit_url:{
                type:'string',
                source:'meta',
                meta:'bitstream_rebit_url'
            }
        },
        edit({attributes,setAttributes}){
            const [preview,setPreview] = useState(null);
            const [loading,setLoading] = useState(false);
            const [error,setError] = useState(null);
            const blockProps = useBlockProps ? useBlockProps() : {};
            
            const fetchPreview = async (url) => {
                if (!url || !url.trim()) {
                    setPreview(null);
                    return;
                }
                
                // Check if bitstream_ajax is available
                if (!window.bitstream_ajax) {
                    console.error('bitstream_ajax not available');
                    setError('Configuration error: AJAX not available');
                    return;
                }
                
                setLoading(true);
                setError(null);
                
                console.log('Fetching preview for:', url);
                console.log('Post ID:', bitstream_ajax.post_id);
                console.log('AJAX URL:', bitstream_ajax.ajax_url);
                console.log('Nonce:', bitstream_ajax.og_fetch_nonce);
                
                try {
                    const response = await fetch(bitstream_ajax.ajax_url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded',
                        },
                        body: new URLSearchParams({
                            action: 'bitstream_fetch_og_data',
                            url: url,
                            post_id: bitstream_ajax.post_id || 0,
                            nonce: bitstream_ajax.og_fetch_nonce
                        })
                    });
                    
                    console.log('Response status:', response.status);
                    const data = await response.json();
                    console.log('Response data:', data);
                    
                    if (data.success) {
                        setPreview(data.data);
                        setError(null);
                    } else {
                        setError(data.data || 'Failed to fetch preview');
                        setPreview(null);
                    }
                } catch (err) {
                    console.error('Fetch error:', err);
                    setError('Failed to fetch preview');
                    setPreview(null);
                } finally {
                    setLoading(false);
                }
            };
            
            useEffect(() => {
                if (attributes.bitstream_rebit_url) {
                    fetchPreview(attributes.bitstream_rebit_url);
                }
            }, [attributes.bitstream_rebit_url]);
            
            // Use the meta value if block attribute is empty
            const postMeta = useSelect(select => {
                return select('core/editor').getEditedPostAttribute('meta');
            }, []);
            
            const currentUrl = attributes.bitstream_rebit_url || (postMeta && postMeta.bitstream_rebit_url) || '';
            
            // Sync block attributes with meta if they differ
            useEffect(() => {
                if (postMeta && postMeta.bitstream_rebit_url && !attributes.bitstream_rebit_url) {
                    console.log('BitStream: Syncing block attribute with meta value:', postMeta.bitstream_rebit_url);
                    setAttributes({bitstream_rebit_url: postMeta.bitstream_rebit_url});
                }
            }, [postMeta, attributes.bitstream_rebit_url]);
            
            const onURLChange = (value) => {
                setAttributes({bitstream_rebit_url: value});
            };
            
            return [
                wp.element.createElement(InspectorControls,null,
                    wp.element.createElement(PanelBody,{title:'ReBit Settings',initialOpen:true},
                        wp.element.createElement(TextControl,{
                            label:'ReBit URL',
                            value:currentUrl,
                            onChange:onURLChange,
                            help:'Enter the URL you want to share'
                        })
                    )
                ),
                wp.element.createElement('div',blockProps,
                    !currentUrl ? 
                        wp.element.createElement(Placeholder,{
                            icon:'admin-links',
                            label:'ReBit URL',
                            instructions:'Paste or type a URL to share external content'
                        },
                            wp.element.createElement(TextControl,{
                                placeholder:'https://example.com',
                                value:currentUrl,
                                onChange:onURLChange,
                                style:{marginBottom:'10px'}
                            })
                        ) :
                        wp.element.createElement('div',{
                            style:{
                                border:'1px solid var(--bitstream-border, #ddd)',
                                borderRadius:'8px',
                                padding:'16px',
                                backgroundColor:'var(--bitstream-surface-alt, #f9f9f9)'
                            }
                        },
                            wp.element.createElement('div',{
                                style:{
                                    marginBottom:'12px',
                                    fontSize:'14px',
                                    fontWeight:'600',
                                    color:'var(--bitstream-accent, #2c6e49)'
                                }
                            },'🔗 ReBit URL'),
                            wp.element.createElement(TextControl,{
                                value:attributes.bitstream_rebit_url || '',
                                onChange:onURLChange,
                                placeholder:'https://example.com',
                                style:{marginBottom:'12px'}
                            }),
                            loading && wp.element.createElement('div',{
                                style:{
                                    display:'flex',
                                    alignItems:'center',
                                    gap:'8px',
                                    color:'var(--bitstream-text-muted, #666)',
                                    fontSize:'14px'
                                }
                            },
                                wp.element.createElement(Spinner),
                                'Loading preview...'
                            ),
                            error && wp.element.createElement('div',{
                                style:{
                                    color:'#d63638',
                                    fontSize:'14px',
                                    marginTop:'8px'
                                }
                            }, error),
                            preview && !loading && wp.element.createElement('div',{
                                style:{
                                    border:'1px solid var(--bitstream-border-strong, #ccc)',
                                    borderRadius:'6px',
                                    overflow:'hidden',
                                    backgroundColor:'white',
                                    marginTop:'12px'
                                }
                            },
                                preview.image && wp.element.createElement('img',{
                                    src:preview.image,
                                    alt:'',
                                    style:{
                                        width:'100%',
                                        height:'auto',
                                        display:'block'
                                    }
                                }),
                                wp.element.createElement('div',{
                                    style:{padding:'12px'}
                                },
                                    preview.title && wp.element.createElement('h4',{
                                        style:{
                                            margin:'0 0 8px 0',
                                            fontSize:'16px',
                                            fontWeight:'600'
                                        }
                                    }, preview.title),
                                    preview.description && wp.element.createElement('p',{
                                        style:{
                                            margin:'0',
                                            fontSize:'14px',
                                            color:'var(--bitstream-text-muted, #666)',
                                            lineHeight:'1.4'
                                        }
                                    }, preview.description)
                                )
                            )
                        )
                )
            ];
        },
        save(){return null;}
    });
    
    if(window.location.search.includes('rebit=1')&&select('core/editor')&&select('core/editor').isEditedPostNew()){
        dispatch('core/block-editor').insertBlock(createBlock('bitstream/rebit-url'));
        
        // Handle shared content from Android share sheet - check all possible parameter names
        const urlParams = new URLSearchParams(window.location.search);
        console.log('BitStream: All URL parameters:', Array.from(urlParams.entries()));
        
        // Check both the original share target params and our transformed params
        const sharedUrl = urlParams.get('shared_url') || urlParams.get('url');
        const sharedTitle = urlParams.get('shared_title') || urlParams.get('title');
        const sharedText = urlParams.get('shared_text') || urlParams.get('text');
        
        console.log('BitStream: Extracted parameters:', {
            sharedUrl: sharedUrl,
            sharedTitle: sharedTitle,
            sharedText: sharedText
        });
        
        if (sharedUrl) {
            console.log('BitStream: Shared content detected - URL:', sharedUrl);
            
            // Multiple attempts to populate the block with increasing delays
            const attemptToPopulateBlock = (attempt = 1, maxAttempts = 10) => {
                console.log(`BitStream: Attempt ${attempt} to populate ReBit block`);
                
                const blocks = select('core/block-editor').getBlocks();
                console.log('BitStream: Available blocks:', blocks.map(b => ({name: b.name, clientId: b.clientId, attributes: b.attributes})));
                
                const rebitBlock = blocks.find(block => block.name === 'bitstream/rebit-url');
                
                if (rebitBlock) {
                    console.log('BitStream: Found ReBit block:', rebitBlock);
                    console.log('BitStream: Current block attributes:', rebitBlock.attributes);
                    
                    // Try to update the block attributes
                    try {
                        dispatch('core/block-editor').updateBlockAttributes(rebitBlock.clientId, {
                            bitstream_rebit_url: decodeURIComponent(sharedUrl)
                        });
                        console.log('BitStream: Successfully updated block attributes');
                        
                        // Also try to update the meta directly
                        dispatch('core/editor').editPost({
                            meta: { bitstream_rebit_url: decodeURIComponent(sharedUrl) }
                        });
                        console.log('BitStream: Successfully updated post meta');
                        
                    } catch (error) {
                        console.error('BitStream: Error updating block:', error);
                    }
                    
                } else if (attempt < maxAttempts) {
                    console.log(`BitStream: ReBit block not found, retrying in ${attempt * 100}ms...`);
                    setTimeout(() => attemptToPopulateBlock(attempt + 1, maxAttempts), attempt * 100);
                } else {
                    console.error('BitStream: Could not find ReBit block after', maxAttempts, 'attempts');
                    
                    // Last resort: try to insert a new block with the URL
                    try {
                        const newBlock = createBlock('bitstream/rebit-url', {
                            bitstream_rebit_url: decodeURIComponent(sharedUrl)
                        });
                        dispatch('core/block-editor').insertBlock(newBlock);
                        console.log('BitStream: Inserted new ReBit block as fallback');
                    } catch (error) {
                        console.error('BitStream: Failed to insert fallback block:', error);
                    }
                }
            };
            
            // Start the first attempt immediately
            attemptToPopulateBlock();
        } else {
            console.log('BitStream: No shared URL detected in parameters');
        }
    }
    
    // Handle quoted bit display in block editor
    console.log('BitStream: Script loaded, checking for quoted_bit parameter');
    console.log('BitStream: Current URL:', window.location.href);
    console.log('BitStream: Search params:', window.location.search);
    
    if(window.location.search.includes('quoted_bit=')) {
        console.log('BitStream: Quoted bit detected in URL');
        const urlParams = new URLSearchParams(window.location.search);
        const quotedBitId = urlParams.get('quoted_bit');
        console.log('BitStream: Quoted bit ID:', quotedBitId);
        
        if(quotedBitId) {
            console.log('BitStream: Starting quote display process');
            console.log('BitStream: Checking if editor is new post...');
            
            // Function to check if we're in a new post
            const checkIfNewPost = () => {
                // Fallback 1: check URL for new post indicators
                const urlCheck = window.location.href.includes('post-new.php');
                console.log('BitStream: URL check for post-new.php:', urlCheck);
                
                // Fallback 2: check if post ID is present (new posts don't have IDs yet)
                const postIdCheck = !window.location.href.includes('post=');
                console.log('BitStream: No existing post ID found:', postIdCheck);
                
                // For quote functionality, we want to proceed if it's a new post OR if we have a quoted_bit parameter
                const hasQuotedBit = window.location.search.includes('quoted_bit=');
                console.log('BitStream: Has quoted_bit parameter:', hasQuotedBit);
                
                // If we have a quoted_bit parameter on a post-new.php page, we should proceed
                const shouldProceed = urlCheck && postIdCheck && hasQuotedBit;
                console.log('BitStream: Should proceed with quote display:', shouldProceed);
                
                // Also try WordPress editor API as additional info (but don't block on it)
                if (typeof select !== 'undefined' && select('core/editor') && select('core/editor').isEditedPostNew) {
                    const isNew = select('core/editor').isEditedPostNew();
                    console.log('BitStream: WordPress editor says isNew:', isNew);
                }
                
                return shouldProceed;
            };
            
            if (checkIfNewPost()) {
                console.log('BitStream: Confirmed this is a new post, proceeding with quote display');
                
                // Add debugging
                console.log('BitStream: Looking for quoted bit ID:', quotedBitId);
                console.log('BitStream: bitstream_ajax available:', typeof window.bitstream_ajax);
                
                // Check if bitstream_ajax is available
                if (!window.bitstream_ajax) {
                    console.error('BitStream: bitstream_ajax not available, trying fallback...');
                    // Fallback: try to find AJAX URL from WordPress
                    const ajaxUrl = '/wp-admin/admin-ajax.php';
                    window.bitstream_ajax = {
                        ajax_url: ajaxUrl,
                        og_fetch_nonce: 'fallback'
                    };
                }
            
            // Wait for editor to be ready - try multiple approaches
            let attempts = 0;
            const maxAttempts = 50;
            
            const findEditorElement = (selector) => {
                let element = document.querySelector(selector);
                if (element) return element;
                
                const iframes = document.querySelectorAll('iframe');
                for (let i = 0; i < iframes.length; i++) {
                    try {
                        const iframe = iframes[i];
                        if (iframe.contentDocument) {
                            element = iframe.contentDocument.querySelector(selector);
                            if (element) return element;
                        }
                    } catch (e) {
                        // Ignore cross-origin frame access errors
                    }
                }
                return null;
            };
            
            const waitForEditor = () => {
                attempts++;
                console.log('BitStream: Attempt', attempts, 'looking for editor...');
                
                const editorElement = findEditorElement('.edit-post-visual-editor') || 
                                    findEditorElement('.block-editor-writing-flow') ||
                                    findEditorElement('.editor-styles-wrapper') ||
                                    findEditorElement('[data-type="core/post-content"]') ||
                                    findEditorElement('.wp-block-post-content') ||
                                    findEditorElement('.edit-post-layout__content');
                                    
                console.log('BitStream: Editor element found:', editorElement);
                
                if (!editorElement && attempts < maxAttempts) {
                    setTimeout(waitForEditor, 200);
                    return;
                }
                
                if (!editorElement) {
                    console.error('BitStream: Could not find editor after', maxAttempts, 'attempts');
                    // Try to show quote info in a different way
                    showQuoteInAlternativeWay(quotedBitId);
                    return;
                }
                
                showQuoteInEditor(editorElement, quotedBitId);
            };
            
            const showQuoteInEditor = (editorElement, quotedBitId) => {
                // Try multiple insertion points
                const contentArea = findEditorElement('.editor-styles-wrapper') || 
                                  findEditorElement('.block-editor-writing-flow') ||
                                  findEditorElement('.edit-post-visual-editor') ||
                                  editorElement;
                                  
                let targetDoc = document;
                if (contentArea && contentArea.ownerDocument) {
                    targetDoc = contentArea.ownerDocument;
                }
                
                const quotedPreview = targetDoc.createElement('div');
                quotedPreview.id = 'bitstream-quoted-preview';
                quotedPreview.style.cssText = 
                    'margin: 16px 0;' +
                    'padding: 16px;' +
                    'border: 1px solid var(--bitstream-border, #ddd);' +
                    'border-radius: 8px;' +
                    'background: var(--bitstream-surface-alt, #f9f9f9);' +
                    'border-left: 4px solid var(--bitstream-accent, #2c6e49);' +
                    'position: relative;' +
                    'z-index: 1000;' +
                    'font-family: inherit;';
                quotedPreview.innerHTML = '<div style="color: var(--bitstream-text-muted, #666); margin-bottom: 8px;">Loading quoted bit...</div>';
                
                if (contentArea) {
                    contentArea.insertBefore(quotedPreview, contentArea.firstChild);
                    console.log('BitStream: Preview element inserted');
                } else {
                    // Fallback: insert after the editor toolbar
                    const toolbar = findEditorElement('.edit-post-header') || 
                                  findEditorElement('.block-editor-header');
                    if (toolbar && toolbar.parentNode) {
                        toolbar.parentNode.insertBefore(quotedPreview, toolbar.nextSibling);
                        console.log('BitStream: Preview element inserted after toolbar');
                    } else {
                        // Last resort: append to body
                        targetDoc.body.insertBefore(quotedPreview, targetDoc.body.firstChild);
                        console.log('BitStream: Preview element inserted at top of body');
                    }
                }
                
                // Fetch the quoted bit content
                console.log('BitStream: Fetching quoted bit content...');
                fetchQuotedBitContent(quotedBitId, quotedPreview);
            };
            
            const showQuoteInAlternativeWay = (quotedBitId) => {
                // Show at the very top of the page if editor isn't found
                const notice = document.createElement('div');
                notice.style.cssText = 
                    'position: fixed;' +
                    'top: 32px;' +
                    'left: 0;' +
                    'right: 0;' +
                    'background: var(--bitstream-accent, #2c6e49);' +
                    'color: var(--bitstream-accent-contrast, #fff);' +
                    'padding: 12px;' +
                    'text-align: center;' +
                    'z-index: 10000;' +
                    'font-family: inherit;';
                notice.innerHTML = 'You are quoting Bit #' + quotedBitId + '. Loading quote content...';
                document.body.appendChild(notice);
                
                fetchQuotedBitContent(quotedBitId, notice);
            };
            
            const fetchQuotedBitContent = (quotedBitId, container) => {
                fetch(window.bitstream_ajax.ajax_url, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: new URLSearchParams({
                        action: 'bitstream_get_quoted_bit',
                        quoted_bit_id: quotedBitId,
                        nonce: window.bitstream_ajax.og_fetch_nonce
                    })
                })
                .then(response => {
                    console.log('BitStream: AJAX response status:', response.status);
                    return response.json();
                })
                .then(data => {
                    console.log('BitStream: AJAX response:', data);
                    if(data.success) {
                        container.innerHTML = 
                            '<div style="display: flex; align-items: center; margin-bottom: 12px; color: var(--bitstream-accent, #2c6e49); font-weight: 600;">' +
                                '<i class="fa-solid fa-quote-left" style="margin-right: 8px;"></i>' +
                                'Quoting Bit #' + quotedBitId + ' by ' + data.data.author + ' • ' + data.data.timestamp +
                            '</div>' +
                            '<div style="border-left: 3px solid var(--bitstream-border-strong, #ccc); padding-left: 12px; color: var(--bitstream-text-secondary, #555);">' +
                                data.data.content +
                            '</div>';
                        console.log('BitStream: Quote content loaded successfully');
                        
                        // Store the quoted bit ID for saving
                        const hiddenInput = document.createElement('input');
                        hiddenInput.type = 'hidden';
                        hiddenInput.name = 'bitstream_quoted_bit';
                        hiddenInput.value = quotedBitId;
                        
                        // Find the form and append the hidden input
                        const form = document.querySelector('form[name="post"]') || document.querySelector('#post');
                        if (form) {
                            form.appendChild(hiddenInput);
                        } else {
                            // Fallback: append to body and ensure it gets submitted
                            document.body.appendChild(hiddenInput);
                            
                            // Listen for form submissions to ensure our data is included
                            document.addEventListener('submit', function(e) {
                                const submitForm = e.target;
                                if (submitForm && (submitForm.name === 'post' || submitForm.id === 'post')) {
                                    const existingInput = submitForm.querySelector('input[name="bitstream_quoted_bit"]');
                                    if (!existingInput) {
                                        const clonedInput = hiddenInput.cloneNode(true);
                                        submitForm.appendChild(clonedInput);
                                    }
                                }
                            });
                        }
                        
                    } else {
                        container.innerHTML = '<div style="color: #d63638;">Failed to load quoted bit: ' + (data.data || 'Unknown error') + '</div>';
                    }
                })
                .catch(err => {
                    console.error('BitStream: Failed to fetch quoted bit:', err);
                    container.innerHTML = '<div style="color: #d63638;">Failed to load quoted bit content. Error: ' + err.message + '</div>';
                });
            };
            
            waitForEditor();
            } else {
                console.log('BitStream: Not a new post, skipping quote display');
            }
        } else {
            console.log('BitStream: No quoted bit ID found');
        }
    } else {
        console.log('BitStream: No quoted_bit parameter found in URL');
    }
    
    // Handle PWA shortcut for ReBit creation
    if (new URLSearchParams(window.location.search).has('rebit')) {
        console.log('BitStream: ReBit shortcut detected, auto-inserting ReBit block');
        
        // Check for shared parameters immediately
        const currentParams = new URLSearchParams(window.location.search);
        console.log('BitStream: Current page parameters:', Array.from(currentParams.entries()));
        
        const sharedUrl = currentParams.get('shared_url') || currentParams.get('url');
        const sharedTitle = currentParams.get('shared_title') || currentParams.get('title');
        const sharedText = currentParams.get('shared_text') || currentParams.get('text');
        
        console.log('BitStream: Checking for shared parameters:', {
            sharedUrl: sharedUrl,
            sharedTitle: sharedTitle,
            sharedText: sharedText
        });
        
        // Wait for editor to be ready
        const insertRebitBlock = () => {
            const {insertBlocks} = dispatch('core/block-editor');
            const {getBlocks} = select('core/block-editor');
            
            // Check if editor is ready and no blocks exist yet
            if (insertBlocks && getBlocks().length === 0) {
                const rebitBlock = createBlock('bitstream/rebit-url');
                insertBlocks(rebitBlock);
                console.log('BitStream: ReBit block auto-inserted');
                
                // If we have a shared URL, populate it immediately
                if (sharedUrl) {
                    console.log('BitStream: Populating ReBit block with shared URL:', sharedUrl);
                    
                    setTimeout(() => {
                        const blocks = select('core/block-editor').getBlocks();
                        const newRebitBlock = blocks.find(block => block.name === 'bitstream/rebit-url');
                        
                        if (newRebitBlock) {
                            dispatch('core/block-editor').updateBlockAttributes(newRebitBlock.clientId, {
                                bitstream_rebit_url: decodeURIComponent(sharedUrl)
                            });
                            
                            dispatch('core/editor').editPost({
                                meta: { bitstream_rebit_url: decodeURIComponent(sharedUrl) }
                            });
                            
                            console.log('BitStream: ReBit block populated successfully');
                        }
                    }, 100);
                }
            } else {
                // Try again in a moment if editor isn't ready
                setTimeout(insertRebitBlock, 100);
            }
        };
        
        // Start trying to insert the block
        setTimeout(insertRebitBlock, 500);
    }
    
    // ========== MEDIA INSERTION FOR PWA SHARED MEDIA ==========
    // Check if we have media_ids from PWA share target
    if (window.bitstream_ajax && window.bitstream_ajax.media_ids && window.bitstream_ajax.media_ids.length > 0) {
        console.log("=== BitStream: MEDIA INSERTION SCRIPT START ===");
        console.log("BitStream: Media IDs to insert:", window.bitstream_ajax.media_ids);
        
        async function fetchMediaDetails(mediaId) {
            try {
                const response = await fetch(`/wp-json/wp/v2/media/${mediaId}`);
                if (!response.ok) {
                    console.error("BitStream: Failed to fetch media:", response.status);
                    return null;
                }
                const media = await response.json();
                console.log("BitStream: Fetched media details:", media);
                return media;
            } catch (error) {
                console.error("BitStream: Error fetching media:", error);
                return null;
            }
        }
        
        async function insertMediaBlocks() {
            try {
                if (!window.wp || !window.wp.data || !window.wp.blocks) {
                    console.log("BitStream: WordPress editor not ready for media insertion");
                    return false;
                }
                
                const { select, dispatch } = window.wp.data;
                const { createBlock } = window.wp.blocks;
                const blockEditor = select("core/block-editor");
                const blockDispatcher = dispatch("core/block-editor");
                const editor = select("core/editor");
                
                if (!blockEditor || !blockDispatcher || !editor) {
                    console.log("BitStream: Block editor not available yet");
                    return false;
                }
                
                // Make sure editor is fully initialized
                const currentPost = editor.getCurrentPost();
                if (!currentPost || !currentPost.type) {
                    console.log("BitStream: Editor not fully initialized");
                    return false;
                }
                
                const blocks = blockEditor.getBlocks();
                console.log("BitStream: Current blocks:", blocks.length);
                
                // Fetch media details and create blocks
                const mediaBlocks = [];
                for (const mediaId of window.bitstream_ajax.media_ids) {
                    console.log("BitStream: Fetching details for media ID:", mediaId);
                    const media = await fetchMediaDetails(mediaId);
                    
                    if (media) {
                        console.log("BitStream: Creating block with full media data");
                        console.log("BitStream: Media type:", media.media_type);
                        console.log("BitStream: Media mime type:", media.mime_type);
                        console.log("BitStream: Media source URL:", media.source_url);
                        
                        // Determine if it's an image or video
                        const mediaType = media.media_type || 'image';
                        const mimeType = media.mime_type || '';
                        
                        // Check both media_type and mime_type for video detection
                        const isVideo = mediaType === 'video' || mimeType.startsWith('video/');
                        
                        if (isVideo) {
                            console.log("BitStream: Creating VIDEO block");
                            const videoBlock = createBlock("core/video", {
                                id: mediaId,
                                src: media.source_url,
                                caption: media.caption?.rendered || ''
                            });
                            mediaBlocks.push(videoBlock);
                        } else {
                            console.log("BitStream: Creating IMAGE block");
                            const imageBlock = createBlock("core/image", {
                                id: mediaId,
                                url: media.source_url,
                                alt: media.alt_text || '',
                                caption: media.caption?.rendered || '',
                                sizeSlug: "large"
                            });
                            mediaBlocks.push(imageBlock);
                        }
                    } else {
                        console.error("BitStream: Failed to fetch media details for ID:", mediaId);
                    }
                }
                
                // Insert blocks at the beginning
                if (mediaBlocks.length > 0) {
                    blockDispatcher.insertBlocks(mediaBlocks, 0);
                    console.log("BitStream: Inserted", mediaBlocks.length, "media blocks");
                    return true;
                }
                
                return false;
            } catch (error) {
                console.error("BitStream: Error inserting media blocks:", error);
                return false;
            }
        }
        
        // Try to insert media blocks, retry if editor not ready
        async function waitForMediaInsertion(attempt = 1, maxAttempts = 20) {
            console.log("BitStream: Attempt", attempt, "to insert media");
            const success = await insertMediaBlocks();
            
            if (!success && attempt < maxAttempts) {
                setTimeout(() => waitForMediaInsertion(attempt + 1, maxAttempts), 500);
            } else if (success) {
                console.log("=== BitStream: MEDIA INSERTION COMPLETE ===");
            } else {
                console.error("BitStream: Failed to insert media after", maxAttempts, "attempts");
            }
        }
        
        setTimeout(() => waitForMediaInsertion(), 1000);
    }
})();
