/**
 * NVN Notarize Editor
 * PDF (PDF.js), images (JPG/PNG), and a DOCX/DOC fallback.
 *
 * COORDINATE CONTRACT
 * -------------------
 * x / y          normalized (0–1) TOP-LEFT corner of the mark's box BEFORE it is
 *                turned, relative to the page as shown (after any page turn).
 * width/height   normalized size of that box, relative to page width / height.
 * rotation       degrees CLOCKWISE about the box's centre — CSS's convention.
 *                PdfNotarizationService turns it into TCPDF's counter-clockwise
 *                one; nothing else should need to know there are two.
 * page_rotations {page: 90|180|270} — pages the notary turned upright. Marks
 *                are stored against the turned page, so the sealer turns the
 *                page first and draws the marks after.
 *
 * Everything on screen is drawn FROM the placement records, never the other
 * way round. Zoom, page turns and window resizes just lay the records out
 * again at the new size, so none of them can move a mark by accident.
 */
(function () {
    'use strict';

    var cfg        = window.NVN_EDITOR;
    var placements = [];
    var activeTool = null;
    var selected   = null;
    var pages      = {};   // pageNum → page record (see addPage)
    var pageOrder  = [];
    var dirty      = false;

    /* Clicks that immediately follow a drag/resize must not place a new item. */
    var suppressClickUntil = 0;

    var MIN_SIZE   = 14;        // px — smallest a mark may be resized to
    var SNAP_DEG   = 6;         // a turn this close to 0/90/180/270 snaps to it
    var ZOOM_MIN   = 0.5;
    var ZOOM_MAX   = 4;
    var DPR        = Math.min(window.devicePixelRatio || 1, 2);
    /* iOS Safari refuses canvases much past 16.7M pixels and draws nothing. */
    var MAX_CANVAS_PX = 16000000;

    var zoom      = 1;
    var kind      = null;       // 'pdf' | 'image' | 'flow' (docx/doc fallback)
    var pdfDoc    = null;
    var imageEl   = null;
    var gesture   = null;       // the drag / pinch / resize / turn in progress
    var renderTimer = null;

    var wrap      = document.getElementById('pdf-wrap');
    var viewer    = document.getElementById('pdf-viewer') || (wrap && wrap.parentElement);
    var loadingEl = document.getElementById('pdf-loading');
    var statusEl  = document.getElementById('editor-status');
    var zoomLabel = document.getElementById('zoom-label');
    var selBar    = document.getElementById('sel-ctl');

    var savedTurns = normalizeTurns(cfg.pageRotations);

    function setStatus(msg, isError) {
        if (statusEl) {
            statusEl.textContent = msg;
            statusEl.style.color = isError ? 'var(--danger)' : '';
        }
    }

    function hideLoading() {
        if (loadingEl) { loadingEl.remove(); loadingEl = null; }
    }

    function markDirty() {
        dirty = true;
        setStatus('Unsaved changes — they are saved automatically when you finalize.');
    }

    function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

    function normAngle(a) {
        a = a % 360;
        if (a < 0) a += 360;
        a = Math.round(a * 10) / 10;
        return a >= 360 ? 0 : a;
    }

    /* Snap to the nearest quarter turn when close to it, else whole degrees. */
    function snapAngle(a, free) {
        if (free) return normAngle(a);
        var q = Math.round(a / 90) * 90;
        return normAngle(Math.abs(a - q) <= SNAP_DEG ? q : Math.round(a));
    }

    function normalizeTurns(raw) {
        var out = {};
        if (!raw || typeof raw !== 'object') return out;
        Object.keys(raw).forEach(function (k) {
            var deg = parseInt(raw[k], 10);
            if ([90, 180, 270].indexOf(deg) !== -1) out[parseInt(k, 10)] = deg;
        });
        return out;
    }

    function fitWidth() {
        return Math.max(200, (viewer ? viewer.clientWidth : 800) - 44);
    }

    /* ── Route by file type ──────────────────────────────────────────── */

    var ext = (cfg.fileExt || '').toLowerCase();

    if (ext === 'pdf') {
        loadPdf();
    } else if (ext === 'jpg' || ext === 'jpeg' || ext === 'png' || ext === 'gif' || ext === 'webp') {
        loadImage();
    } else if (ext === 'docx') {
        loadDocx();
    } else if (ext === 'doc') {
        showDocFallback();
    } else {
        loadPdf();   // last resort
    }

    /* ══════════════════════════════════════════════════════════════════
       PDF — PDF.js renderer
    ══════════════════════════════════════════════════════════════════ */

    function loadPdf() {
        if (typeof pdfjsLib === 'undefined') {
            setStatus('PDF viewer not loaded. Please refresh.', true);
            return;
        }
        kind = 'pdf';
        pdfjsLib.GlobalWorkerOptions.workerSrc =
            'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

        pdfjsLib.getDocument({ url: cfg.documentUrl, withCredentials: true }).promise.then(function (doc) {
            pdfDoc = doc;
            var chain = Promise.resolve();
            for (var i = 1; i <= doc.numPages; i++) {
                (function (n) {
                    chain = chain.then(function () {
                        return doc.getPage(n).then(function (page) {
                            /* Scale 1 with the page's own /Rotate applied — the
                               same upright size FPDI reports on the server. */
                            var vp = page.getViewport({ scale: 1 });
                            addPage(n, vp.width, vp.height, false);
                        });
                    });
                })(i);
            }
            return chain;
        }).then(function () {
            hideLoading();
            layoutAll();
            loadExistingPlacements();
        }).catch(function (err) {
            hideLoading();
            setStatus('Could not load PDF: ' + err.message, true);
        });
    }

    function renderPdfPage(pg, ratio, key) {
        pdfDoc.getPage(pg.n).then(function (page) {
            if (pg.renderedKey !== key) return;          // superseded while loading
            var rotation = (page.rotate + pg.rot) % 360;
            var vp1   = page.getViewport({ scale: 1, rotation: rotation });
            var vp    = page.getViewport({ scale: (pg.dispW / vp1.width) * ratio, rotation: rotation });

            var canvas = document.createElement('canvas');
            canvas.width  = Math.round(vp.width);
            canvas.height = Math.round(vp.height);
            canvas.className = 'nvn-canvas';

            if (pg.task) { try { pg.task.cancel(); } catch (_) {} }
            pg.task = page.render({ canvasContext: canvas.getContext('2d'), viewport: vp });
            pg.task.promise.then(function () {
                if (pg.renderedKey !== key) return;
                /* Swapped in only when finished, so zooming never flashes white. */
                swapCanvas(pg, canvas);
            }).catch(function () { /* cancelled by a newer render */ });
        });
    }

    function swapCanvas(pg, canvas) {
        if (pg.canvas) pg.canvas.remove();
        pg.canvas = canvas;
        pg.el.insertBefore(canvas, pg.el.firstChild);
    }

    /* ══════════════════════════════════════════════════════════════════
       IMAGE — one page
    ══════════════════════════════════════════════════════════════════ */

    function loadImage() {
        kind = 'image';
        var img = new window.Image();
        img.onload = function () {
            hideLoading();
            imageEl = img;
            /* naturalWidth/Height are AFTER the browser has applied the photo's
               EXIF orientation. The sealer applies the same orientation before
               it draws (see App\Support\ImageOrientation), so a phone photo is
               upright in both places rather than only here. */
            addPage(1, img.naturalWidth, img.naturalHeight, false);
            layoutAll();
            loadExistingPlacements();
        };
        img.onerror = function () {
            hideLoading();
            setStatus('Could not load image document. It may be corrupted or inaccessible.', true);
        };
        img.src = cfg.documentUrl;
    }

    function renderImagePage(pg, ratio, key) {
        var canvas = document.createElement('canvas');
        canvas.width  = Math.round(pg.dispW * ratio);
        canvas.height = Math.round(pg.dispH * ratio);
        canvas.className = 'nvn-canvas';

        var cw = canvas.width, ch = canvas.height;
        var ctx = canvas.getContext('2d');
        ctx.imageSmoothingQuality = 'high';
        /* Clockwise page turns, in canvas space (y down, so +angle is clockwise). */
        if (pg.rot === 90)       { ctx.translate(cw, 0);  ctx.rotate(Math.PI / 2);  ctx.drawImage(imageEl, 0, 0, ch, cw); }
        else if (pg.rot === 180) { ctx.translate(cw, ch); ctx.rotate(Math.PI);      ctx.drawImage(imageEl, 0, 0, cw, ch); }
        else if (pg.rot === 270) { ctx.translate(0, ch);  ctx.rotate(-Math.PI / 2); ctx.drawImage(imageEl, 0, 0, ch, cw); }
        else                     { ctx.drawImage(imageEl, 0, 0, cw, ch); }

        if (pg.renderedKey === key) swapCanvas(pg, canvas);
    }

    /* ══════════════════════════════════════════════════════════════════
       DOCX — mammoth.js → HTML (only when the server could not make a PDF)
    ══════════════════════════════════════════════════════════════════ */

    function loadDocx() {
        if (typeof mammoth === 'undefined') {
            setStatus('DOCX renderer not loaded. Please refresh.', true);
            return;
        }
        kind = 'flow';
        if (loadingEl) loadingEl.textContent = 'Converting DOCX…';

        fetch(cfg.documentUrl, { credentials: 'include' })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.arrayBuffer();
            })
            .then(function (buf) { return mammoth.convertToHtml({ arrayBuffer: buf }); })
            .then(function (result) {
                hideLoading();
                var w = Math.min(fitWidth(), 794);
                var h = 1123;

                var contentDiv = document.createElement('div');
                contentDiv.innerHTML = result.value || '<p style="color:#888">No content extracted.</p>';
                contentDiv.style.cssText = [
                    'padding:40px 50px', 'font-family:Georgia,serif', 'font-size:14px',
                    'line-height:1.7', 'color:#1f2933', 'background:#fff',
                    'box-sizing:border-box', 'width:100%', 'min-height:' + h + 'px',
                    'pointer-events:none',
                ].join(';');

                var pg = addPage(1, w, h, true);
                pg.el.style.width = w + 'px';
                pg.el.style.height = 'auto';
                pg.el.style.minHeight = h + 'px';
                pg.head.style.width = w + 'px';
                pg.el.insertBefore(contentDiv, pg.el.firstChild);

                requestAnimationFrame(function () {
                    pg.dispW = pg.el.offsetWidth;
                    pg.dispH = pg.el.offsetHeight;
                });

                // The preview is one long page while the sealed file is A4
                // pages, so a mark cannot be guaranteed to land where it was
                // dropped — say so plainly rather than let it be discovered
                // after sealing.
                setStatus('This Word file could not be converted to PDF, so the preview below is approximate '
                    + 'and marks may not land exactly where you place them. Ask the client for a PDF if the '
                    + 'sealed copy comes out wrong.', true);

                loadExistingPlacements();
            })
            .catch(function (err) {
                hideLoading();
                setStatus('Could not convert DOCX: ' + err.message, true);
            });
    }

    /* ══════════════════════════════════════════════════════════════════
       DOC — no browser renderer; an A4-shaped blank with a warning
    ══════════════════════════════════════════════════════════════════ */

    function showDocFallback() {
        hideLoading();
        kind = 'flow';
        var w = Math.min(fitWidth(), 794);
        // A4's proportions whatever the screen width: placements are fractions
        // of the page, so the box must have the same shape everywhere.
        var h = Math.round(w * 1123 / 794);

        var notice = document.createElement('div');
        notice.style.cssText = [
            'display:flex', 'flex-direction:column', 'align-items:center',
            'justify-content:center', 'gap:12px', 'height:100%',
            'color:#888', 'font-size:13px', 'text-align:center', 'padding:40px',
        ].join(';');
        notice.innerHTML = [
            '<svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">',
            '<path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/>',
            '<polyline points="14 2 14 8 20 8"/></svg>',
            '<strong style="color:#555">.DOC format cannot be previewed in the browser.</strong>',
            '<span>You can still place your signature, stamp and other elements below — they will be applied when you finalize. <a href="' + cfg.documentUrl + '" target="_blank" style="color:var(--brand)">Download original</a> to review in Word.</span>',
        ].join('');

        var pg = addPage(1, w, h, true);
        pg.dispW = w; pg.dispH = h;
        pg.el.style.width = w + 'px';
        pg.el.style.height = h + 'px';
        pg.head.style.width = w + 'px';
        pg.el.style.background = '#f5f5f5';
        pg.el.insertBefore(notice, pg.el.firstChild);

        loadExistingPlacements();
    }

    /* ══════════════════════════════════════════════════════════════════
       Pages
    ══════════════════════════════════════════════════════════════════ */

    var observer = ('IntersectionObserver' in window && viewer)
        ? new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                var pg = pages[en.target.dataset.page];
                if (!pg) return;
                pg.visible = en.isIntersecting;
                if (pg.visible) ensureRendered(pg);
            });
        }, { root: viewer, rootMargin: '900px 0px' })
        : null;

    /**
     * @param {number}  baseW, baseH  upright size at scale 1 (PDF points, or image pixels)
     * @param {boolean} flow          a fixed-size fallback page: no zoom, no turning
     */
    function addPage(n, baseW, baseH, flow) {
        var box = document.createElement('div');
        box.className = 'nvn-page-box';
        box.dataset.page = n;

        var head = document.createElement('div');
        head.className = 'nvn-page-head';
        var label = document.createElement('span');
        label.textContent = 'Page ' + n;
        head.appendChild(label);

        if (!flow) {
            var turn = document.createElement('button');
            turn.type = 'button';
            turn.className = 'nvn-page-turn';
            turn.title = 'Turn this page a quarter turn clockwise';
            turn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg> Turn page';
            turn.addEventListener('click', function () { turnPage(n, 90); });
            head.appendChild(turn);
        }

        var pageDiv = document.createElement('div');
        pageDiv.className = 'nvn-page';

        var overlay = document.createElement('div');
        overlay.className = 'nvn-overlay';
        overlay.dataset.page = n;
        pageDiv.appendChild(overlay);

        box.appendChild(head);
        box.appendChild(pageDiv);
        wrap.appendChild(box);

        var pg = {
            n: n, box: box, head: head, el: pageDiv, overlay: overlay, canvas: null,
            baseW: baseW, baseH: baseH,
            rot: flow ? 0 : (savedTurns[n] || 0),
            flow: !!flow, dispW: baseW, dispH: baseH,
            renderedKey: null, task: null, visible: !observer,
        };
        pages[n] = pg;
        pageOrder.push(n);

        wireOverlay(overlay, n);
        if (observer && !flow) observer.observe(box);
        return pg;
    }

    /** The page's upright size after the notary's turn, at scale 1. */
    function orientedBase(pg) {
        return (pg.rot % 180) ? { w: pg.baseH, h: pg.baseW } : { w: pg.baseW, h: pg.baseH };
    }

    function sizePage(pg) {
        if (pg.flow) return;
        var b     = orientedBase(pg);
        var scale = Math.min(fitWidth() / b.w, 2) * zoom;
        pg.dispW  = b.w * scale;
        pg.dispH  = b.h * scale;
        pg.el.style.width   = pg.dispW + 'px';
        pg.el.style.height  = pg.dispH + 'px';
        pg.head.style.width = pg.dispW + 'px';
    }

    function pageDims(pg) {
        if (pg.flow) {
            return { W: pg.overlay.offsetWidth || pg.dispW, H: pg.overlay.offsetHeight || pg.dispH };
        }
        return { W: pg.dispW, H: pg.dispH };
    }

    /** Lay everything out again at the current zoom and page turns. */
    function layoutAll() {
        pageOrder.forEach(function (n) { sizePage(pages[n]); });
        placements.forEach(layout);
        scheduleRender();
    }

    /* Repainting a canvas is the slow part, so it waits for the gesture to
       settle. Until then the old picture is stretched to the new size. */
    function scheduleRender() {
        clearTimeout(renderTimer);
        renderTimer = setTimeout(function () {
            pageOrder.forEach(function (n) { ensureRendered(pages[n]); });
        }, 140);
    }

    function ensureRendered(pg) {
        if (pg.flow || !pg.visible) return;
        var key = pg.dispW.toFixed(1) + 'x' + pg.dispH.toFixed(1) + '@' + pg.rot;
        if (pg.renderedKey === key) return;
        pg.renderedKey = key;

        var ratio = Math.min(DPR, Math.sqrt(MAX_CANVAS_PX / Math.max(1, pg.dispW * pg.dispH)));
        if (kind === 'pdf') renderPdfPage(pg, ratio, key);
        else if (kind === 'image') renderImagePage(pg, ratio, key);
    }

    /**
     * Turn a page a quarter turn clockwise, taking its marks with it.
     *
     * Like turning a sheet of paper with stamps already on it: each mark's
     * centre moves to where that spot of the page went, the mark turns by the
     * same quarter, and it keeps its real size on the page.
     */
    function turnPage(n, delta) {
        var pg = pages[n];
        if (!pg || pg.flow) return;

        var steps = ((delta / 90) % 4 + 4) % 4;

        for (var s = 0; s < steps; s++) {
            var b = orientedBase(pg);
            placements.forEach(function (p) {
                if (p.page !== n || p.width == null) return;
                var cx = p.x + p.width / 2, cy = p.y + p.height / 2;
                var w = p.width * b.w / b.h;  // same real width on the new shape
                var h = p.height * b.h / b.w;
                var ncx = 1 - cy, ncy = cx;   // (u, v) → (1 − v, u) for a clockwise quarter
                p.width = w; p.height = h;
                p.x = ncx - w / 2; p.y = ncy - h / 2;
                p.rotation = normAngle((p.rotation || 0) + 90);
            });
            pg.rot = (pg.rot + 90) % 360;
        }

        if (steps) {
            layoutAll();
            markDirty();
            setStatus('Page ' + n + ' turned. Remember to save.');
        }
    }

    /* ══════════════════════════════════════════════════════════════════
       Zoom — buttons, two-finger pinch, and Ctrl + wheel / trackpad pinch
    ══════════════════════════════════════════════════════════════════ */

    function zoomable() { return kind === 'pdf' || kind === 'image'; }

    function zoomTo(z, clientX, clientY) {
        if (!zoomable() || !viewer) return;
        z = clamp(z, ZOOM_MIN, ZOOM_MAX);
        if (Math.abs(z - zoom) < 0.001) return;

        var r = viewer.getBoundingClientRect();
        if (clientX == null) { clientX = r.left + r.width / 2; clientY = r.top + r.height / 2; }
        var ox = clientX - r.left, oy = clientY - r.top;

        /* Keep the point under the fingers (or the middle) where it is. */
        var fx = (viewer.scrollLeft + ox) / Math.max(1, viewer.scrollWidth);
        var fy = (viewer.scrollTop  + oy) / Math.max(1, viewer.scrollHeight);

        zoom = z;
        layoutAll();

        viewer.scrollLeft = fx * viewer.scrollWidth  - ox;
        viewer.scrollTop  = fy * viewer.scrollHeight - oy;
        if (zoomLabel) zoomLabel.textContent = Math.round(zoom * 100) + '%';
    }

    document.querySelectorAll('[data-zoom]').forEach(function (b) {
        b.addEventListener('click', function () {
            var act = b.dataset.zoom;
            if (act === 'in')  zoomTo(zoom * 1.25);
            if (act === 'out') zoomTo(zoom / 1.25);
            if (act === 'fit') zoomTo(1);
        });
    });

    if (viewer) {
        viewer.addEventListener('wheel', function (e) {
            if (!e.ctrlKey || !zoomable()) return;   // a trackpad pinch arrives as ctrl+wheel
            e.preventDefault();
            zoomTo(zoom * Math.exp(-e.deltaY * 0.01), e.clientX, e.clientY);
        }, { passive: false });

        var pinch = null;
        viewer.addEventListener('touchstart', function (e) {
            if (gesture || e.touches.length !== 2 || !zoomable()) return;
            pinch = { d0: touchDist(e.touches), z0: zoom };
        }, { passive: true });
        viewer.addEventListener('touchmove', function (e) {
            if (!pinch || e.touches.length !== 2 || gesture) return;
            e.preventDefault();
            var m = touchMid(e.touches);
            zoomTo(pinch.z0 * touchDist(e.touches) / Math.max(1, pinch.d0), m.x, m.y);
        }, { passive: false });
        viewer.addEventListener('touchend', function (e) {
            if (e.touches.length < 2) pinch = null;
        });
    }

    function touchDist(t) { return Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY); }
    function touchMid(t)  { return { x: (t[0].clientX + t[1].clientX) / 2, y: (t[0].clientY + t[1].clientY) / 2 }; }

    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(layoutAll, 150);   // a phone turned on its side
    });

    /* ══════════════════════════════════════════════════════════════════
       Drop / click wiring
    ══════════════════════════════════════════════════════════════════ */

    function wireOverlay(overlay, pageNum) {
        overlay.addEventListener('dragover', function (e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            overlay.style.background = 'rgba(84,180,53,.09)';
        });
        overlay.addEventListener('dragleave', function () {
            overlay.style.background = '';
        });
        overlay.addEventListener('drop', function (e) {
            e.preventDefault();
            overlay.style.background = '';
            try {
                var raw = e.dataTransfer.getData('application/nvn-tool');
                if (!raw) return;
                var rect = overlay.getBoundingClientRect();
                placeTool(JSON.parse(raw), pageNum,
                    (e.clientX - rect.left) / rect.width,
                    (e.clientY - rect.top)  / rect.height);
            } catch (_) {}
        });

        overlay.addEventListener('click', function (e) {
            /* Clicks on an existing item (or its handles) select — never place. */
            if (e.target !== overlay) return;
            /* A drag or resize that ended on this overlay also fires a click. */
            if (Date.now() < suppressClickUntil) return;

            if (!activeTool) { select(null); return; }

            var rect = overlay.getBoundingClientRect();
            placeTool(activeTool, pageNum,
                (e.clientX - rect.left) / rect.width,
                (e.clientY - rect.top)  / rect.height);

            /* One click, one item. Drag the tool from the toolbar to place several. */
            setActiveTool(null);
        });
    }

    /* ══════════════════════════════════════════════════════════════════
       Placement creation
    ══════════════════════════════════════════════════════════════════ */

    function placeTool(tool, pageNum, cx, cy) {
        var textValue = (tool.textValue !== undefined && tool.textValue !== null) ? tool.textValue : null;

        if (tool.tool === 'text' && (textValue === '' || textValue === null)) {
            textValue = prompt('Enter text to place on the document:');
            if (!textValue || !textValue.trim()) return;
            textValue = textValue.trim();
        }

        var p = {
            _id:        'p' + Date.now() + Math.random().toString(36).slice(2),
            type:       tool.tool === 'asset' ? 'asset' : 'text',
            asset_id:   tool.tool === 'asset' ? (tool.assetId || null) : null,
            asset_url:  tool.tool === 'asset' ? (tool.assetUrl || null) : null,
            /* The client's own signature image. Drawn and moved exactly like a
               notary asset, but it is never one — hence its own field. */
            signature_document_id: tool.tool === 'asset' ? (tool.clientDocId || null) : null,
            text_value: textValue,
            page:       pageNum,
            /* Held as the CENTRE until renderPlacement knows how big it is. */
            x: clamp(cx, 0, 1),
            y: clamp(cy, 0, 1),
            width: null, height: null,
            rotation: 0,
        };

        placements.push(p);
        renderPlacement(p, true);
        select(p);
        markDirty();
    }

    /* ══════════════════════════════════════════════════════════════════
       Geometry — the only code that turns records into pixels and back
    ══════════════════════════════════════════════════════════════════ */

    /** Pixel centre and size of a placement on its page as currently shown. */
    function geom(p) {
        var d = pageDims(pages[p.page]);
        var w = p.width * d.W, h = p.height * d.H;
        return { cx: p.x * d.W + w / 2, cy: p.y * d.H + h / 2, w: w, h: h, W: d.W, H: d.H };
    }

    /**
     * Write a pixel centre/size/angle back onto the record, kept on the page.
     *
     * "On the page" means the outline as drawn: a turned mark's corners, not
     * its unturned box, are what must stay inside the edges.
     */
    function setGeom(p, cx, cy, w, h, rot) {
        var d = pageDims(pages[p.page]);
        rot = normAngle(rot === undefined ? (p.rotation || 0) : rot);
        w = clamp(w, MIN_SIZE, d.W * 1.5);
        h = clamp(h, MIN_SIZE, d.H * 1.5);

        var r  = rot * Math.PI / 180;
        var hw = (Math.abs(w * Math.cos(r)) + Math.abs(h * Math.sin(r))) / 2;
        var hh = (Math.abs(w * Math.sin(r)) + Math.abs(h * Math.cos(r))) / 2;
        cx = (hw * 2 >= d.W) ? d.W / 2 : clamp(cx, hw, d.W - hw);
        cy = (hh * 2 >= d.H) ? d.H / 2 : clamp(cy, hh, d.H - hh);

        p.rotation = rot;
        p.width    = w / d.W;
        p.height   = h / d.H;
        p.x        = (cx - w / 2) / d.W;
        p.y        = (cy - h / 2) / d.H;
        layout(p);
    }

    /** Put a placement's element where its record says. */
    function layout(p) {
        var el = p._el;
        if (!el || p.width == null || !pages[p.page]) return;
        var d = pageDims(pages[p.page]);
        var w = p.width * d.W, h = p.height * d.H;
        el.style.left      = (p.x * d.W) + 'px';
        el.style.top       = (p.y * d.H) + 'px';
        el.style.width     = w + 'px';
        el.style.height    = h + 'px';
        el.style.transform = p.rotation ? 'rotate(' + p.rotation + 'deg)' : '';
        if (p.type === 'text') syncTextSize(el, h);
    }

    /** Text scales with its box, so resizing an initials/date item changes its size. */
    function syncTextSize(el, h) {
        var span = el.querySelector('.nvn-placement-text');
        if (span) span.style.fontSize = Math.max(6, h * 0.58) + 'px';
    }

    /* ══════════════════════════════════════════════════════════════════
       Render a placement element
    ══════════════════════════════════════════════════════════════════ */

    /**
     * @param {boolean} centerMode true → p.x/p.y are a centre point, and the
     *                             size is not known until the content is.
     */
    function renderPlacement(p, centerMode) {
        var pg = pages[p.page];
        if (!pg) return;

        var el = document.createElement('div');
        el.className = 'nvn-placement nvn-placement--' + p.type;
        el.dataset.pid = p._id;
        p._el = el;

        var del = document.createElement('button');
        del.type = 'button';
        del.className = 'del-btn';
        del.innerHTML = '&times;';
        del.title = 'Remove this item';
        del.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
        del.addEventListener('click', function (e) {
            e.stopPropagation();
            removePlacement(p);
        });

        var rotKnob = document.createElement('span');
        rotKnob.className = 'nvn-rot';
        rotKnob.title = 'Drag to turn (hold Shift for fine angles)';

        function sizeFromContent(w, h) {
            if (centerMode) {
                var d = pageDims(pg);
                centerMode = false;
                setGeom(p, p.x * d.W, p.y * d.H, w, h, p.rotation);
            } else if (p.width == null) {
                setGeom(p, 0, 0, w, h, p.rotation);
            }
        }

        if (p.type === 'asset' && p.asset_url) {
            var img = document.createElement('img');
            img.className = 'nvn-placement-img';
            img.draggable = false;
            img.onload = function () {
                var aspect = (img.naturalWidth / img.naturalHeight) || 1;
                var d = pageDims(pg);
                var w = Math.min(0.22 * d.W, 160 * zoom);
                sizeFromContent(w, w / aspect);
            };
            img.onerror = function () {
                el.classList.add('is-broken');
                var warn = document.createElement('span');
                warn.textContent = '⚠ Image';
                el.appendChild(warn);
                sizeFromContent(100 * zoom, 40 * zoom);
            };
            img.src = p.asset_url;
            el.appendChild(img);
        } else {
            var span = document.createElement('span');
            span.className = 'nvn-placement-text';
            span.textContent = p.text_value || '';
            el.appendChild(span);
        }

        el.appendChild(del);
        el.appendChild(rotKnob);
        ['nw', 'ne', 'sw', 'se'].forEach(function (corner) {
            var hnd = document.createElement('span');
            hnd.className = 'nvn-handle nvn-handle--' + corner;
            hnd.dataset.corner = corner;
            el.appendChild(hnd);
        });

        pg.overlay.appendChild(el);

        if (p.width != null && p.height != null) {
            layout(p);
        } else if (p.type !== 'asset' || !p.asset_url) {
            /* Text: measure its natural extent, then freeze into a box. */
            el.style.width = 'auto';
            el.style.height = 'auto';
            /* Measured now, not in a requestAnimationFrame: reading
               offsetWidth forces layout anyway, and a frame callback never
               runs in a background tab, which left the mark unsized: it
               could not be moved or turned, and the save dropped it. */
            sizeFromContent((el.offsetWidth || 80) * zoom, (el.offsetHeight || 24) * zoom);
        }

        wirePlacement(el, p, rotKnob);
    }

    function removePlacement(p) {
        placements = placements.filter(function (q) { return q._id !== p._id; });
        if (selected === p) select(null);
        if (p._el) p._el.remove();
        markDirty();
    }

    /* ══════════════════════════════════════════════════════════════════
       Selection, and the bar that acts on the selected mark
    ══════════════════════════════════════════════════════════════════ */

    function select(p) {
        if (selected && selected._el) selected._el.classList.remove('is-selected');
        selected = p;
        if (p && p._el) p._el.classList.add('is-selected');
        if (selBar) selBar.hidden = !p;
    }

    /** Turn by `delta` degrees, or resize by `factor`, about the mark's centre. */
    function nudgeSelected(delta, factor) {
        if (!selected || selected.width == null) return;
        var g = geom(selected);
        var rot = (selected.rotation || 0) + (delta || 0);
        if (delta && Math.abs(delta) === 90) rot = Math.round(rot / 90) * 90;
        setGeom(selected, g.cx, g.cy, g.w * (factor || 1), g.h * (factor || 1), rot);
        markDirty();
    }

    document.querySelectorAll('[data-sel]').forEach(function (b) {
        b.addEventListener('click', function () {
            var act = b.dataset.sel;
            if (act === 'rot-left')  nudgeSelected(-90);
            if (act === 'rot-right') nudgeSelected(90);
            if (act === 'rot-reset' && selected) nudgeSelected(-(selected.rotation || 0));
            if (act === 'smaller')   nudgeSelected(0, 1 / 1.15);
            if (act === 'larger')    nudgeSelected(0, 1.15);
            if (act === 'delete' && selected) removePlacement(selected);
        });
    });

    /* Delete removes the selected item; arrows nudge; R turns; + and − resize. */
    document.addEventListener('keydown', function (e) {
        if (!selected || !selected._el) return;
        var tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

        if (e.key === 'Delete' || e.key === 'Backspace') {
            e.preventDefault();
            removePlacement(selected);
            return;
        }
        if (e.key === 'r' || e.key === 'R') { e.preventDefault(); nudgeSelected(e.shiftKey ? -90 : 90); return; }
        if (e.key === '+' || e.key === '=') { e.preventDefault(); nudgeSelected(0, 1.1); return; }
        if (e.key === '-' || e.key === '_') { e.preventDefault(); nudgeSelected(0, 1 / 1.1); return; }

        var step = e.shiftKey ? 10 : 1;
        var dx = 0, dy = 0;
        if (e.key === 'ArrowLeft')       dx = -step;
        else if (e.key === 'ArrowRight') dx = step;
        else if (e.key === 'ArrowUp')    dy = -step;
        else if (e.key === 'ArrowDown')  dy = step;
        else return;

        e.preventDefault();
        var g = geom(selected);
        setGeom(selected, g.cx + dx, g.cy + dy, g.w, g.h);
        markDirty();
    });

    /* ══════════════════════════════════════════════════════════════════
       Gestures — one set of pointer listeners for mouse, pen and touch

       On a mark:      one finger (or the mouse) moves it; a second finger
                       turns that into a pinch that resizes and twists it.
       On a corner:    resize, keeping proportions (Shift stretches freely).
       On the knob:    turn about the centre, snapping to quarter turns.
    ══════════════════════════════════════════════════════════════════ */

    function wirePlacement(el, p, rotKnob) {
        el.addEventListener('pointerdown', function (e) {
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            if (e.target.classList.contains('del-btn')) return;
            /* A second finger on the same mark was already taken into the
               gesture by the document-level listener; starting afresh here
               would throw the pinch away. */
            if (gesture && gesture.type === 'mark' && gesture.pts[e.pointerId]) { e.stopPropagation(); return; }
            e.stopPropagation();
            e.preventDefault();
            select(p);
            if (p.width == null) return;   // still sizing itself

            if (e.target === rotKnob) {
                startTurn(e, p);
            } else if (e.target.classList.contains('nvn-handle')) {
                startResize(e, p, e.target.dataset.corner);
            } else {
                startMove(e, p);
            }
        });

        el.addEventListener('click', function (e) {
            e.stopPropagation();   // never let a click on a mark reach the overlay
        });
        el.addEventListener('dblclick', function (e) {
            e.stopPropagation();
            removePlacement(p);
        });
    }

    function pointerXY(e) { return { x: e.clientX, y: e.clientY }; }

    function startMove(e, p) {
        gesture = { type: 'mark', p: p, pts: {}, moved: false };
        gesture.pts[e.pointerId] = pointerXY(e);
        beginMarkPhase(gesture);
    }

    /* (Re)start a move or pinch from the fingers currently down. Called again
       whenever a finger lands or lifts, so going from one finger to two and
       back never makes the mark jump. */
    function beginMarkPhase(g) {
        var ids = Object.keys(g.pts);
        g.start = { geo: geom(g.p), rot: g.p.rotation || 0, pts: {} };
        ids.forEach(function (id) { g.start.pts[id] = { x: g.pts[id].x, y: g.pts[id].y }; });
        g.mode = ids.length >= 2 ? 'pinch' : 'drag';
        if (g.mode === 'pinch') {
            var a = g.pts[ids[0]], b = g.pts[ids[1]];
            g.ids = [ids[0], ids[1]];
            g.start.d   = Math.hypot(b.x - a.x, b.y - a.y) || 1;
            g.start.ang = Math.atan2(b.y - a.y, b.x - a.x) * 180 / Math.PI;
            g.start.mid = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
        }
    }

    function startResize(e, p, corner) {
        var g0 = geom(p);
        gesture = {
            type: 'resize', p: p, id: e.pointerId, moved: true,
            sx: (corner === 'ne' || corner === 'se') ? 1 : -1,
            sy: (corner === 'sw' || corner === 'se') ? 1 : -1,
            start: { x: e.clientX, y: e.clientY, geo: g0, aspect: g0.h > 0 ? g0.w / g0.h : 1 },
        };
    }

    function startTurn(e, p) {
        var r = p._el.getBoundingClientRect();   // the turned outline's box shares its centre
        gesture = {
            type: 'turn', p: p, id: e.pointerId, moved: true,
            c: { x: r.left + r.width / 2, y: r.top + r.height / 2 },
            geo: geom(p),
        };
    }

    /* A second finger anywhere joins a mark gesture already under way — marks
       are often too small to land two fingertips on. */
    document.addEventListener('pointerdown', function (e) {
        if (!gesture || gesture.type !== 'mark' || e.pointerType !== 'touch') return;
        if (gesture.pts[e.pointerId] || Object.keys(gesture.pts).length >= 2) return;
        e.preventDefault();
        gesture.pts[e.pointerId] = pointerXY(e);
        beginMarkPhase(gesture);
    }, true);

    document.addEventListener('pointermove', function (e) {
        var g = gesture;
        if (!g) return;

        if (g.type === 'mark') {
            if (!g.pts[e.pointerId]) return;
            e.preventDefault();
            g.pts[e.pointerId] = pointerXY(e);
            var s = g.start, geo = s.geo;

            if (g.mode === 'drag') {
                var st = s.pts[e.pointerId];
                var dx = e.clientX - st.x, dy = e.clientY - st.y;
                if (Math.abs(dx) > 2 || Math.abs(dy) > 2) g.moved = true;
                setGeom(g.p, geo.cx + dx, geo.cy + dy, geo.w, geo.h);
            } else {
                var a = g.pts[g.ids[0]], b = g.pts[g.ids[1]];
                var scale = (Math.hypot(b.x - a.x, b.y - a.y) || 1) / s.d;
                var ang   = Math.atan2(b.y - a.y, b.x - a.x) * 180 / Math.PI;
                var mid   = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
                g.moved = true;
                setGeom(g.p,
                    geo.cx + (mid.x - s.mid.x), geo.cy + (mid.y - s.mid.y),
                    geo.w * scale, geo.h * scale,
                    snapAngle(s.rot + (ang - s.ang), false));
                setStatus('Turned ' + Math.round(g.p.rotation) + '°');
            }
            return;
        }

        if (e.pointerId !== g.id) return;
        e.preventDefault();

        if (g.type === 'resize') {
            var st0 = g.start, geo0 = st0.geo;
            var rad = (g.p.rotation || 0) * Math.PI / 180;
            var cos = Math.cos(rad), sin = Math.sin(rad);
            var sdx = e.clientX - st0.x, sdy = e.clientY - st0.y;
            /* The pointer's travel in the mark's own (turned) frame. */
            var ldx = ( sdx * cos + sdy * sin) * g.sx;
            var ldy = (-sdx * sin + sdy * cos) * g.sy;

            var w = geo0.w + ldx, h = geo0.h + ldy;
            var free = e.shiftKey && e.pointerType === 'mouse';
            if (!free) {
                if (Math.abs(ldx) / geo0.w >= Math.abs(ldy) / geo0.h) h = w / st0.aspect;
                else                                                  w = h * st0.aspect;
            }
            w = Math.max(MIN_SIZE, w); h = Math.max(MIN_SIZE, h);

            /* The opposite corner stays put: shift the centre by half the
               growth, turned back into page space. */
            var lx = (w - geo0.w) / 2 * g.sx, ly = (h - geo0.h) / 2 * g.sy;
            setGeom(g.p,
                geo0.cx + lx * cos - ly * sin,
                geo0.cy + lx * sin + ly * cos,
                w, h);
        } else if (g.type === 'turn') {
            var deg = Math.atan2(e.clientY - g.c.y, e.clientX - g.c.x) * 180 / Math.PI + 90;
            setGeom(g.p, g.geo.cx, g.geo.cy, g.geo.w, g.geo.h, snapAngle(deg, e.shiftKey));
            setStatus('Turned ' + Math.round(g.p.rotation) + '°' + (e.shiftKey ? '' : ' — hold Shift for fine angles'));
        }
    }, { passive: false });

    function endPointer(e) {
        var g = gesture;
        if (!g) return;

        if (g.type === 'mark') {
            if (!g.pts[e.pointerId]) return;
            delete g.pts[e.pointerId];
            if (Object.keys(g.pts).length) { beginMarkPhase(g); return; }
        } else if (e.pointerId !== g.id) {
            return;
        }

        gesture = null;
        if (g.moved) {
            markDirty();
            /* Swallow the click the browser fires after the drag, so an armed
               tool cannot drop a duplicate at the release point. */
            suppressClickUntil = Date.now() + 250;
        }
    }
    document.addEventListener('pointerup', endPointer);
    document.addEventListener('pointercancel', endPointer);

    /* ══════════════════════════════════════════════════════════════════
       Load existing (saved) placements
    ══════════════════════════════════════════════════════════════════ */

    function loadExistingPlacements() {
        if (!Array.isArray(cfg.existing) || !cfg.existing.length) return;
        cfg.existing.forEach(function (row) {
            var p = {
                _id:        'p-saved-' + row.id,
                type:       row.type,
                asset_id:   row.asset_id   || null,
                signature_document_id: row.signature_document_id || null,
                asset_url:  row.asset_id
                    ? (cfg.assetUrl + '/' + row.asset_id)
                    : (row.signature_document_id
                        ? (cfg.clientSigUrl + '/' + row.signature_document_id)
                        : null),
                text_value: row.text_value || null,
                page:       parseInt(row.page, 10) || 1,
                x:          parseFloat(row.x)      || 0,
                y:          parseFloat(row.y)      || 0,
                width:      row.width  != null ? parseFloat(row.width)  : null,
                height:     row.height != null ? parseFloat(row.height) : null,
                rotation:   parseFloat(row.rotation) || 0,
            };
            placements.push(p);
            renderPlacement(p, false);   // stored values are already top-left
        });
        setStatus(cfg.existing.length + ' saved placement(s) loaded.');
    }

    /* ══════════════════════════════════════════════════════════════════
       Save
    ══════════════════════════════════════════════════════════════════ */

    function currentTurns() {
        var out = {};
        pageOrder.forEach(function (n) { if (pages[n].rot) out[n] = pages[n].rot; });
        return out;
    }

    function savePlacements() {
        var body = {
            placements: placements.filter(function (p) { return p.width != null; }).map(function (p) {
                return {
                    type:       p.type,
                    asset_id:   p.asset_id   || null,
                    signature_document_id: p.signature_document_id || null,
                    text_value: p.text_value || null,
                    page:       p.page,
                    x:          p.x,
                    y:          p.y,
                    width:      p.width  || null,
                    height:     p.height || null,
                    rotation:   p.rotation || 0,
                };
            }),
            /* Refused by the server if the uploader has swapped the file since
               this page loaded — marks made on the old pages would land on the
               new ones wherever the coordinates happen to fall. */
            document_version: cfg.documentVersion || null,
        };
        /* Only where pages can be turned, so the fallback views never clear a
           turn they cannot show. "Nothing turned" is sent as an explicit zero
           rather than an empty object, so the key always arrives with a value
           and the server always knows this editor meant "upright". */
        if (kind === 'pdf' || kind === 'image') {
            var turns = currentTurns();
            body.page_rotations = Object.keys(turns).length ? turns : { 1: 0 };
        }

        return fetch(cfg.saveUrl, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
            body:    JSON.stringify(body),
        }).then(function (r) {
            if (!r.ok) {
                /* Say what the server said. "HTTP 422" told the notary nothing. */
                return r.json().then(function (b) {
                    throw new Error((b && b.message) || ('HTTP ' + r.status));
                }, function () {
                    throw new Error('HTTP ' + r.status);
                });
            }
            return r.json();
        }).then(function (data) {
            dirty = false;
            return data;
        });
    }

    /* The tab strip in notarize.blade flushes this document before leaving. */
    cfg.save    = savePlacements;
    cfg.isDirty = function () { return dirty; };

    document.getElementById('save-btn').addEventListener('click', function () {
        setStatus('Saving…');
        savePlacements().then(function (data) {
            setStatus('Saved ' + data.saved + ' placement(s). Click "Finalize & seal" when ready.');
        }).catch(function (err) {
            setStatus('Save failed: ' + err.message, true);
        });
    });

    /* ══════════════════════════════════════════════════════════════════
       Finalize — ALWAYS persists placements first, or the seal comes out
       without whatever was placed but not yet saved.
    ══════════════════════════════════════════════════════════════════ */

    var finalizeForm = document.getElementById('finalize-form');
    if (finalizeForm) {
        finalizeForm.addEventListener('submit', function (e) {
            if (finalizeForm.dataset.ready === '1') return;   // second pass — let it through
            e.preventDefault();

            if (!placements.length) {
                setStatus('Place at least your signature, stamp or seal before sealing the document.', true);
                return;
            }
            if (!confirm('Finalize and seal this document? All ' + placements.length +
                         ' placement(s) will be baked in and this cannot be undone.')) {
                return;
            }

            var btn = finalizeForm.querySelector('button');
            if (btn) btn.disabled = true;
            setStatus('Saving placements…');

            savePlacements().then(function (data) {
                setStatus('Saved ' + data.saved + ' placement(s). Sealing document…');
                finalizeForm.dataset.ready = '1';
                finalizeForm.submit();
            }).catch(function (err) {
                if (btn) btn.disabled = false;
                setStatus('Could not save placements: ' + err.message + ' — document was NOT sealed.', true);
            });
        });
    }

    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });

    /* ══════════════════════════════════════════════════════════════════
       Toolbar wiring
    ══════════════════════════════════════════════════════════════════ */

    function setActiveTool(tool, btn) {
        document.querySelectorAll('.tool').forEach(function (b) { b.classList.remove('tool-active'); });
        activeTool = tool;

        document.querySelectorAll('.nvn-overlay').forEach(function (ov) {
            ov.style.cursor = tool ? 'crosshair' : 'default';
        });

        if (tool && btn) btn.classList.add('tool-active');
        if (tool) setStatus('Now tap the page where it should go.');
    }

    document.querySelectorAll('.tool').forEach(function (btn) {
        var toolData = {
            tool:      btn.dataset.tool,
            assetId:   btn.dataset.assetId  || null,
            assetUrl:  btn.dataset.assetUrl || null,
            /* Present only on the client-signature tools; null on a notary mark. */
            clientDocId: btn.dataset.clientDocId || null,
            textValue: btn.hasAttribute('data-text') ? btn.dataset.text : null,
        };

        btn.setAttribute('draggable', 'true');
        btn.addEventListener('dragstart', function (e) {
            e.dataTransfer.setData('application/nvn-tool', JSON.stringify(toolData));
            e.dataTransfer.effectAllowed = 'copy';
        });

        btn.addEventListener('click', function () {
            var same = activeTool
                && activeTool.tool      === toolData.tool
                && activeTool.assetId   === toolData.assetId
                && activeTool.clientDocId === toolData.clientDocId
                && activeTool.textValue === toolData.textValue;

            setActiveTool(same ? null : toolData, btn);
        });
    });

})();
