/**
 * Midvash Bible References - Tooltip Handler
 * 
 * Handles tooltip display for Bible reference links
 * Fetches verse content via AJAX and displays in a styled tooltip
 * 
 * @package Bible_by_Midvash
 */

(function() {
    'use strict';

    // Configuration from WordPress (passed via wp_localize_script)
    const config = window.mvbr_config || {
        ajax_url: '/wp-admin/admin-ajax.php',
        version: 'onbv',
        version_label: 'ONBV',
        show_version: true,
        fallback_message: 'Verse currently unavailable',
        read_more: 'Read more',
        locale: 'pt-br',
        site_url: 'https://midvash.com',
        icon_url: '',
        link_version: false,
        version_copyright: ''
    };

    // Cache for fetched verses
    const verseCache = new Map();

    // Current tooltip element
    let tooltipElement = null;
    let activeLink = null;
    let hideTimeout = null;
    let showTimeout = null;

    // Time to travel from the link to the tooltip (or back) before it hides.
    const HIDE_DELAY = 350;

    // Touch: whether the tooltip was already open for the tapped link when
    // the finger went down (second tap follows the link, first one opens).
    let lastPointerType = '';
    let tapLink = null;
    let tapWasOpen = false;

    /**
     * Escape HTML to prevent XSS
     */
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    /**
     * Version page on midvash.com. site_url already carries the locale
     * segment (none for English).
     */
    function versionPageUrl(version) {
        return config.site_url + '/' + String(version).toLowerCase();
    }

    /**
     * Points the version badge at the version page on midvash.com, or leaves
     * it as plain text when the site did not opt in to the link.
     */
    function setVersionLink(versionLink, version) {
        if (config.link_version) {
            versionLink.href = versionPageUrl(version);
            versionLink.setAttribute('target', '_blank');
            versionLink.setAttribute('rel', 'noopener noreferrer');
        } else {
            versionLink.removeAttribute('href');
            versionLink.removeAttribute('target');
        }
    }

    /**
     * Badge text for a version: the short name from the catalogue ("BL"),
     * or the uppercased slug for a version we have no label for.
     */
    function versionLabel(version) {
        if (String(version).toLowerCase() === String(config.version).toLowerCase() && config.version_label) {
            return config.version_label;
        }
        return String(version).toUpperCase();
    }

    /**
     * Closest reference link around an event target (the "Bible" word link
     * has no verse, so no tooltip). Events also fire on text nodes and on
     * document/window, which have no closest().
     */
    function linkFromEvent(e) {
        let node = e.target;
        if (node && node.nodeType === 3) node = node.parentNode;
        return node && typeof node.closest === 'function' ? node.closest('.mvbr-link[data-midvash-ref]') : null;
    }

    /**
     * Create tooltip element
     */
    function createTooltip() {
        if (tooltipElement) return tooltipElement;

        tooltipElement = document.createElement('div');
        tooltipElement.className = 'mvbr-tooltip mvbr-tooltip--below';
        tooltipElement.setAttribute('role', 'tooltip');
        tooltipElement.setAttribute('aria-hidden', 'true');

        // Static SVG markup is fine via innerHTML (no untrusted input), but
        // the icon URL comes from PHP config — build it as an actual <img>
        // node so aggressive theme sanitizers (e.g. AMP-mode plugins) can't
        // strip the attribute.
        tooltipElement.innerHTML = `
            <div class="mvbr-tooltip__header">
                <span class="mvbr-tooltip__reference"></span>
                <a class="mvbr-tooltip__version-link">
                    <span class="mvbr-tooltip__version"></span>
                </a>
            </div>
            <div class="mvbr-tooltip__content">
                <p class="mvbr-tooltip__text"></p>
            </div>
            <div class="mvbr-tooltip__footer">
                <a class="mvbr-tooltip__read-more" target="_blank" rel="noopener noreferrer">
                    <svg class="mvbr-tooltip__read-more-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>
                        <polyline points="15 3 21 3 21 9"></polyline>
                        <line x1="10" y1="14" x2="21" y2="3"></line>
                    </svg>
                    <span class="mvbr-tooltip__read-more-text"></span>
                </a>
                <span class="mvbr-tooltip__copyright"></span>
            </div>
        `;

        setCopyright(tooltipElement, config.version_copyright);

        if (config.icon_url) {
            const header = tooltipElement.querySelector('.mvbr-tooltip__header');
            const img    = document.createElement('img');
            img.src       = config.icon_url;
            img.alt       = 'Midvash';
            img.className = 'mvbr-tooltip__logo';
            header.insertBefore(img, header.firstChild);
        }

        document.body.appendChild(tooltipElement);

        // Add event listeners for tooltip hover (keep visible when hovering tooltip)
        tooltipElement.addEventListener('mouseenter', function() {
            clearTimeout(hideTimeout);
        });

        tooltipElement.addEventListener('mouseleave', function(e) {
            if (isInsideTooltipOrLink(e.relatedTarget)) return;
            hideTooltip();
        });

        return tooltipElement;
    }

    /**
     * Position tooltip near the link
     */
    function positionTooltip(link) {
        if (!tooltipElement || !link) return;

        const linkRect = link.getBoundingClientRect();
        const tooltipRect = tooltipElement.getBoundingClientRect();
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        const scrollLeft = window.pageXOffset || document.documentElement.scrollLeft;

        // Calculate position
        let top = linkRect.bottom + scrollTop + 10;
        let left = linkRect.left + scrollLeft;

        // Check if tooltip would go off the right edge
        if (left + tooltipRect.width > window.innerWidth - 20) {
            left = window.innerWidth - tooltipRect.width - 20;
        }

        // Check if tooltip would go off the left edge
        if (left < 20) {
            left = 20;
        }

        // Check if tooltip would go below the viewport
        const spaceBelow = window.innerHeight - linkRect.bottom;
        const spaceAbove = linkRect.top;

        if (spaceBelow < tooltipRect.height + 20 && spaceAbove > tooltipRect.height + 20) {
            // Position above the link
            top = linkRect.top + scrollTop - tooltipRect.height - 10;
            tooltipElement.classList.remove('mvbr-tooltip--below');
            tooltipElement.classList.add('mvbr-tooltip--above');
        } else {
            tooltipElement.classList.remove('mvbr-tooltip--above');
            tooltipElement.classList.add('mvbr-tooltip--below');
        }

        tooltipElement.style.top = top + 'px';
        tooltipElement.style.left = left + 'px';

        // Point the arrow at the link even when the tooltip was pushed back
        // inside the viewport.
        const arrowLeft = Math.min(Math.max(linkRect.left + scrollLeft - left + 12, 12), tooltipRect.width - 24);
        tooltipElement.style.setProperty('--mvbr-arrow-left', arrowLeft + 'px');
    }

    /**
     * Version copyright attribution: compact first line in the footer,
     * full multi-line notice on hover via the title attribute. A version
     * licensed from API.Bible shows the whole notice, as its terms ask.
     */
    function setCopyright(tooltip, notice, full) {
        const copyrightEl = tooltip.querySelector('.mvbr-tooltip__copyright');
        if (!copyrightEl) {
            return;
        }
        const text  = typeof notice === 'string' ? notice : '';
        const lines = text.split('\n').map(function(l) { return l.trim(); }).filter(Boolean);
        copyrightEl.textContent = full ? lines.join(' ') : (lines[0] || '');
        copyrightEl.title = text;
    }

    /**
     * Show loading state in tooltip
     */
    function showLoading(reference) {
        const tooltip = createTooltip();
        
        tooltip.classList.add('mvbr-tooltip--loading');
        tooltip.classList.remove('mvbr-tooltip--error');
        
        tooltip.querySelector('.mvbr-tooltip__reference').textContent = reference;
        const versionLink = tooltip.querySelector('.mvbr-tooltip__version-link');
        const versionSpan = tooltip.querySelector('.mvbr-tooltip__version');
        if (config.show_version) {
            versionSpan.textContent = versionLabel(config.version);
            setVersionLink(versionLink, config.version);
            versionLink.style.display = '';
        } else {
            versionLink.style.display = 'none';
        }
        tooltip.querySelector('.mvbr-tooltip__content').innerHTML = '<div class="mvbr-tooltip__loader"></div>';
        tooltip.querySelector('.mvbr-tooltip__footer').style.display = 'none';
    }

    /**
     * Show verse content in tooltip
     */
    function showContent(data, url) {
        const tooltip = createTooltip();
        
        tooltip.classList.remove('mvbr-tooltip--loading', 'mvbr-tooltip--error');
        
        // Set reference
        const reference = data.reference || data.book + ' ' + data.chapter + ':' + data.verse;
        tooltip.querySelector('.mvbr-tooltip__reference').textContent = reference;
        
        // Set version with link
        const versionLink = tooltip.querySelector('.mvbr-tooltip__version-link');
        const versionSpan = tooltip.querySelector('.mvbr-tooltip__version');
        if (config.show_version && data.version) {
            versionSpan.textContent = versionLabel(data.version);
            setVersionLink(versionLink, data.version);
            versionLink.style.display = '';
            versionSpan.style.display = '';
        } else {
            versionLink.style.display = 'none';
        }
        
        // Set content
        let contentHtml = '';
        if (data.verses && Array.isArray(data.verses)) {
            // Multiple verses
            contentHtml = data.verses.map((verse, index) => {
                const verseNum = (data.verse || 1) + index;
                return '<sup class="mvbr-tooltip__verse-number">' + verseNum + '</sup>' + escapeHtml(verse);
            }).join(' ');
        } else if (data.text) {
            // Single verse
            contentHtml = escapeHtml(data.text);
        }
        
        tooltip.querySelector('.mvbr-tooltip__content').innerHTML = 
            '<p class="mvbr-tooltip__text">' + contentHtml + '</p>';
        
        // Attribution sent by the API with the text wins over the catalogue's.
        setCopyright(tooltip, data.copyright || config.version_copyright, !!data.licensed);

        // Licensed (API.Bible) passage: report the view (assets/js/mvbr-fums.js).
        if (data.fums_token && typeof window.mvbrReportFums === 'function') {
            window.mvbrReportFums(data.fums_token, true);
        }

        // Set read more link
        const readMoreLink = tooltip.querySelector('.mvbr-tooltip__read-more');
        const readMoreText = tooltip.querySelector('.mvbr-tooltip__read-more-text');
        readMoreLink.href = url;
        readMoreText.textContent = config.read_more || 'Read more';
        readMoreLink.style.display = '';
        tooltip.querySelector('.mvbr-tooltip__footer').style.display = '';
        
        // Update position after content change
        positionTooltip(activeLink);
    }

    /**
     * Show error state in tooltip
     */
    function showError(message) {
        const tooltip = createTooltip();
        
        tooltip.classList.remove('mvbr-tooltip--loading');
        tooltip.classList.add('mvbr-tooltip--error');
        
        tooltip.querySelector('.mvbr-tooltip__content').innerHTML = `
            <svg class="mvbr-tooltip__error-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>
            </svg>
            <p class="mvbr-tooltip__error-message">${escapeHtml(message || config.fallback_message)}</p>
        `;
        
        tooltip.querySelector('.mvbr-tooltip__footer').style.display = 'none';
    }

    /**
     * Whether a node is the tooltip, the active link, or inside either: moving
     * between them must not hide the tooltip.
     */
    function isInsideTooltipOrLink(node) {
        if (!node || node.nodeType !== 1) return false;
        if (tooltipElement && tooltipElement.contains(node)) return true;
        return !!(activeLink && activeLink.contains(node));
    }

    function isTooltipVisible() {
        return !!(tooltipElement && tooltipElement.classList.contains('mvbr-tooltip--visible'));
    }

    /**
     * Moves the native title to aria-label: the browser's own tooltip would
     * open on top of ours. Done once per link.
     */
    function stashTitle(link) {
        const title = link.getAttribute('title');
        if (title === null) return;
        link.setAttribute('data-mvbr-title', title);
        if (!link.hasAttribute('aria-label')) {
            link.setAttribute('aria-label', title);
        }
        link.removeAttribute('title');
    }

    /**
     * Show tooltip
     */
    function showTooltip(link) {
        clearTimeout(hideTimeout);
        clearTimeout(showTimeout);

        stashTitle(link);
        activeLink = link;
        
        const reference = link.getAttribute('data-midvash-ref');
        const url = link.href;
        const cacheKey = reference + '_' + config.version;

        // Create and position tooltip
        createTooltip();
        
        // Check cache first
        if (verseCache.has(cacheKey)) {
            const cached = verseCache.get(cacheKey);
            showContent(cached, url);
        } else {
            showLoading(reference);
            fetchVerse(reference, url, cacheKey);
        }

        // Position and show
        positionTooltip(link);
        
        showTimeout = setTimeout(function() {
            tooltipElement.classList.add('mvbr-tooltip--visible');
            tooltipElement.setAttribute('aria-hidden', 'false');
        }, 100);
    }

    /**
     * Hide tooltip
     */
    function hideTooltip() {
        clearTimeout(showTimeout);
        
        hideTimeout = setTimeout(function() {
            // Still under the mouse (e.g. the link lost focus because the
            // reader clicked inside the tooltip): keep it open.
            if (tooltipElement && (tooltipElement.matches(':hover') || (activeLink && activeLink.matches(':hover')))) {
                return;
            }
            if (tooltipElement) {
                tooltipElement.classList.remove('mvbr-tooltip--visible');
                tooltipElement.setAttribute('aria-hidden', 'true');
            }
            activeLink = null;
        }, HIDE_DELAY);
    }

    /**
     * Fetch verse from server
     */
    function fetchVerse(reference, url, cacheKey) {
        const params = new URLSearchParams({
            action: 'mvbr_get_verse',
            reference: reference,
            version: config.version
        });

        fetch(config.ajax_url + '?' + params.toString(), {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json'
            }
        })
        .then(function(response) {
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            return response.json();
        })
        .then(function(result) {
            if (result.success && result.data) {
                // Cache the result
                verseCache.set(cacheKey, result.data);
                
                // Only update if this is still the active tooltip
                if (activeLink && activeLink.getAttribute('data-midvash-ref') === reference) {
                    showContent(result.data, url);
                }
            } else {
                throw new Error(result.data?.message || 'Verse not found');
            }
        })
        .catch(function(error) {
            if (window.mvbr_config && window.mvbr_config.debug && typeof console !== 'undefined') {
                console.error('Midvash Tooltip Error:', error);
            }
            if (activeLink && activeLink.getAttribute('data-midvash-ref') === reference) {
                showError(config.fallback_message);
            }
        });
    }

    /**
     * Prefetch every reference on the page in a single request.
     *
     * Runs off the critical path (idle callback / delayed) and fills the same
     * in-memory cache the hover path reads, so tooltips open instantly. A
     * hover that lands before the batch returns simply falls back to the
     * existing single-verse fetch — no coordination needed.
     */
    function prefetchAll() {
        const links = document.querySelectorAll('.mvbr-link[data-midvash-ref]');
        if (!links.length) return;

        const refs = [];
        links.forEach(function(link) {
            const ref = link.getAttribute('data-midvash-ref');
            const cacheKey = ref + '_' + config.version;
            if (ref && refs.indexOf(ref) === -1 && !verseCache.has(cacheKey)) {
                refs.push(ref);
            }
        });
        if (refs.length < 2) return; // A single ref isn't worth a batch round-trip.

        const body = new URLSearchParams({
            action: 'mvbr_get_verses',
            refs: refs.slice(0, 60).join('|'),
            version: config.version
        });

        fetch(config.ajax_url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        })
        .then(function(response) {
            if (!response.ok) throw new Error('Network response was not ok');
            return response.json();
        })
        .then(function(result) {
            if (result.success && result.data) {
                Object.keys(result.data).forEach(function(ref) {
                    if (result.data[ref]) {
                        verseCache.set(ref + '_' + config.version, result.data[ref]);
                    }
                });
            }
        })
        .catch(function(error) {
            // Prefetch is best-effort; hover fetch remains the fallback.
            if (config.debug && typeof console !== 'undefined') {
                console.warn('Midvash prefetch skipped:', error);
            }
        });
    }

    /**
     * Initialize event listeners
     */
    function init() {
        // Use event delegation for efficiency
        document.addEventListener('mouseenter', function(e) {
            const link = linkFromEvent(e);
            if (link) {
                showTooltip(link);
            }
        }, true);

        document.addEventListener('mouseleave', function(e) {
            const link = linkFromEvent(e);
            if (link && !isInsideTooltipOrLink(e.relatedTarget)) {
                hideTooltip();
            }
        }, true);

        // Touch: the first tap on a reference opens the tooltip instead of
        // following the link, a second tap follows it, a tap elsewhere closes.
        document.addEventListener('pointerdown', function(e) {
            lastPointerType = e.pointerType || '';
            tapLink = linkFromEvent(e);
            tapWasOpen = !!(tapLink && tapLink === activeLink && isTooltipVisible());
            if (lastPointerType !== 'mouse' && !tapLink && isTooltipVisible() && !isInsideTooltipOrLink(e.target)) {
                hideTooltip();
            }
        }, true);

        document.addEventListener('click', function(e) {
            if (lastPointerType === 'mouse' || lastPointerType === '') return;
            const link = linkFromEvent(e);
            if (link && link === tapLink && !tapWasOpen) {
                e.preventDefault();
                showTooltip(link);
            }
        }, true);

        document.querySelectorAll('.mvbr-link[data-midvash-ref]').forEach(stashTitle);

        // Handle focus for accessibility
        document.addEventListener('focusin', function(e) {
            const link = linkFromEvent(e);
            if (link) {
                showTooltip(link);
            }
        });

        document.addEventListener('focusout', function(e) {
            const link = linkFromEvent(e);
            if (link) {
                hideTooltip();
            }
        });

        // Handle escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && tooltipElement && tooltipElement.classList.contains('mvbr-tooltip--visible')) {
                hideTooltip();
            }
        });

        // Handle window resize
        let resizeTimeout;
        window.addEventListener('resize', function() {
            clearTimeout(resizeTimeout);
            resizeTimeout = setTimeout(function() {
                if (activeLink && tooltipElement && tooltipElement.classList.contains('mvbr-tooltip--visible')) {
                    positionTooltip(activeLink);
                }
            }, 100);
        });

        // Handle scroll
        let scrollTimeout;
        window.addEventListener('scroll', function() {
            clearTimeout(scrollTimeout);
            scrollTimeout = setTimeout(function() {
                if (activeLink && tooltipElement && tooltipElement.classList.contains('mvbr-tooltip--visible')) {
                    positionTooltip(activeLink);
                }
            }, 50);
        }, { passive: true });
    }

    /**
     * Schedule the batch prefetch off the critical rendering path.
     */
    function schedulePrefetch() {
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(prefetchAll, { timeout: 3000 });
        } else {
            setTimeout(prefetchAll, 1200);
        }
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() {
            init();
            schedulePrefetch();
        });
    } else {
        init();
        schedulePrefetch();
    }

})();
