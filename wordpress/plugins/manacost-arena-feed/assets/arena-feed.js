(function($) {
    'use strict';

    function getConfig() {
        return window.manacostArenaFeed || {};
    }

    function setStatus(feed, message, isError) {
        var status = feed.find('.maf-feed-status');
        status.text(message || '');
        status.toggleClass('is-error', !!isError);
    }

    var DEFAULT_ATTRS = {
        arena_class: 'class',
        arena_hero_class: 'hero-class',
        arena_period: 'period',
        arena_record: 'record',
        arena_sort: 'sort',
        arena_search: null
    };

    function defaultFor(form, name) {
        var attr = DEFAULT_ATTRS[name];
        return attr ? (form.attr('data-default-' + attr) || '') : '';
    }

    function currentValues(form) {
        var values = {};
        form.serializeArray().forEach(function(item) {
            values[item.name] = item.value;
        });
        return values;
    }

    function plural(count, one, few, many) {
        var mod10 = count % 10;
        var mod100 = count % 100;
        if (mod10 === 1 && mod100 !== 11) {
            return one;
        }
        if (mod10 >= 2 && mod10 <= 4 && (mod100 < 10 || mod100 >= 20)) {
            return few;
        }
        return many;
    }

    function refreshFilterState(form) {
        var values = currentValues(form);
        var active = 0;
        Object.keys(DEFAULT_ATTRS).forEach(function(name) {
            var value = values[name] === undefined ? '' : String(values[name]).trim();
            var fallback = name === 'arena_sort' ? 'date' : '';
            if (value !== (defaultFor(form, name) || fallback)) {
                active++;
            }
        });

        form.find('[data-maf-active-count]').text(active).prop('hidden', active === 0);
        form.find('[data-maf-reset]').prop('hidden', active === 0);
    }

    function updateCounts(feed, counts) {
        if (!counts) {
            return;
        }
        feed.find('[data-maf-count]').each(function() {
            var node = $(this);
            var count = parseInt(counts[node.attr('data-maf-count')], 10) || 0;
            node.text(count.toLocaleString('ru-RU'));
            node.closest('.maf-chip').toggleClass('is-empty', count === 0);
        });
    }

    var relativeFormat = window.Intl && window.Intl.RelativeTimeFormat
        ? new window.Intl.RelativeTimeFormat('ru', { numeric: 'auto' })
        : null;

    function startOfDay(date) {
        return new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
    }

    function formatRelative(date) {
        var now = new Date();
        var seconds = Math.round((date.getTime() - now.getTime()) / 1000);
        var days = Math.round((startOfDay(date) - startOfDay(now)) / 86400000);
        if (!relativeFormat || seconds > 300 || days < -7) {
            return '';
        }
        if (seconds > -3600) {
            return relativeFormat.format(Math.min(0, Math.round(seconds / 60)), 'minute');
        }
        if (days === 0) {
            return relativeFormat.format(Math.round(seconds / 3600), 'hour');
        }
        return relativeFormat.format(days, 'day');
    }

    function applyRelativeTimes(root) {
        root.find('time[data-maf-time]').each(function() {
            var node = $(this);
            var date = new Date(node.attr('datetime'));
            var text = isNaN(date.getTime()) ? '' : formatRelative(date);
            if (text) {
                node.text(text);
            }
        });
    }

    function syncCheckedChips(form) {
        form.find('.maf-chip').each(function() {
            var chip = $(this);
            chip.toggleClass('is-checked', chip.find('input').prop('checked'));
        });
    }

    function scheduleApply(form, delay) {
        syncCheckedChips(form);
        form.find('[data-maf-page]').val('1');
        refreshFilterState(form);
        window.clearTimeout(form.data('mafTimer'));
        form.data('mafTimer', window.setTimeout(function() {
            loadFeed(form.closest('.maf-arena-feed'));
        }, delay));
    }

    function serializeFilters(feed) {
        var form = feed.find('[data-maf-filters]');
        var data = form.length ? form.serializeArray() : [];
        var payload = {};

        data.forEach(function(item) {
            payload[item.name] = item.value;
        });

        payload.per_page = feed.data('per-page') || payload.per_page || 12;
        return payload;
    }

    /** The address of the chosen filters and page; the server renders the same choice there. */
    function feedUrl(feed) {
        var form = feed.find('[data-maf-filters]');
        if (!form.length) {
            return window.location.href;
        }

        var params = new URLSearchParams(window.location.search);
        form.serializeArray().forEach(function(item) {
            if (item.name === 'per_page') {
                return;
            }
            var isDefault = item.name === 'arena_page'
                ? item.value === '1'
                : item.value === (defaultFor(form, item.name) || (item.name === 'arena_sort' ? 'date' : ''));
            if (item.value && !isDefault) {
                params.set(item.name, item.value);
            } else {
                params.delete(item.name);
            }
        });

        var query = params.toString();
        return window.location.pathname + (query ? '?' + query : '') + window.location.hash;
    }

    function updateUrlFromFilters(feed, pushHistory) {
        if (!window.history || !window.history.replaceState || !feed.find('[data-maf-filters]').length) {
            return;
        }

        var nextUrl = feedUrl(feed);
        if (pushHistory && window.history.pushState && nextUrl !== window.location.pathname + window.location.search + window.location.hash) {
            window.history.pushState({}, '', nextUrl);
        } else {
            window.history.replaceState({}, '', nextUrl);
        }
    }

    /** A new page is read from its first deck, as in the deck feed: same place under the header. */
    function showFromTop(feed) {
        var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        $('html, body').animate({ scrollTop: feed.find('[data-maf-grid]').offset().top - 150 }, calm ? 0 : 250);
    }

    function loadFeed(feed, pushHistory) {
        var config = getConfig();
        if (!config.ajaxurl) {
            return;
        }

        var payload = serializeFilters(feed);
        payload.action = config.filterAction || 'manacost_arena_filter';
        payload.nonce = config.nonce;

        var existingRequest = feed.data('mafRequest');
        if (existingRequest && existingRequest.readyState !== 4) {
            existingRequest.abort();
        }

        // The status line stands above the decks. After a click on a page number the reader is below them.
        var pages = feed.find('[data-maf-pagination]');
        function failed() {
            setStatus(feed, (config.texts && config.texts.error) || 'Ошибка', true);
            if (pushHistory && window.hsLoadFailed && pages.length) {
                window.hsLoadFailed(pages[0], feedUrl(feed));
            }
        }

        feed.addClass('is-loading');
        setStatus(feed, (config.texts && config.texts.loading) || 'Загрузка...', false);
        if (window.hsLoadFailed) {
            window.hsLoadFailed.clear(pages[0]);
        }

        var request = $.ajax({
            url: config.ajaxurl,
            method: 'POST',
            data: payload
        }).done(function(response) {
            if (!response || !response.success || !response.data) {
                failed();
                return;
            }

            var total = parseInt(response.data.total, 10) || 0;
            feed.find('[data-maf-grid]').html(response.data.html || '');
            feed.find('[data-maf-pagination]').html(response.data.pagination || '');
            updateCounts(feed, response.data.counts);
            applyRelativeTimes(feed);
            setStatus(feed, 'Найдено: ' + total.toLocaleString('ru-RU') + ' ' + plural(total, 'колода', 'колоды', 'колод'), false);
            updateUrlFromFilters(feed, !!pushHistory);
            scheduleWarmFirstLightboxImage(feed);
            if (pushHistory) {
                showFromTop(feed);
            }
        }).fail(function(xhr, status) {
            if (status !== 'abort') {
                failed();
            }
        }).always(function() {
            if (feed.data('mafRequest') === request) {
                feed.removeData('mafRequest');
                feed.removeClass('is-loading');
            }
        });

        feed.data('mafRequest', request);
    }

    function updateStars(card, userRating, avg, count, text) {
        var filled = userRating || Math.round(avg || 0);
        card.attr('data-rating', avg || 0);
        card.attr('data-rating-count', count || 0);
        card.attr('data-user-rating', userRating || 0);
        card.find('.maf-star').each(function() {
            var button = $(this);
            var rating = parseInt(button.data('rating'), 10) || 0;
            button.toggleClass('is-filled', rating <= filled);
            button.toggleClass('is-user', rating === userRating);
            button.attr('aria-checked', rating === userRating ? 'true' : 'false');
        });
        card.find('[data-maf-rating]').toggleClass('has-votes', (count || 0) > 0);
        card.find('[data-maf-rating-text]').text(text || '');
    }

    var lightboxPreloadCache = {};

    function preloadLightboxImage(url, priority) {
        if (!url || lightboxPreloadCache[url]) {
            if (lightboxPreloadCache[url] && priority && 'fetchPriority' in lightboxPreloadCache[url]) {
                lightboxPreloadCache[url].fetchPriority = priority;
            }
            return;
        }

        var image = new Image();
        image.decoding = 'async';
        if ('fetchPriority' in image) {
            image.fetchPriority = priority || 'low';
        }
        image.src = url;
        lightboxPreloadCache[url] = image;
    }

    function getLightboxFullUrl(link) {
        return link.data('mafFull') || link.attr('href') || '';
    }

    function revealFullLightboxImage(lightbox, url, title, fallbackUrl) {
        var fullImage = lightbox.find('.maf-lightbox-full');
        var reveal = function() {
            if (lightbox.data('mafFullUrl') !== url || !lightbox.hasClass('is-open')) {
                return;
            }

            var node = fullImage[0];
            var finish = function() {
                window.requestAnimationFrame(function() {
                    lightbox.removeClass('is-loading').addClass('has-full');
                });
            };

            if (node && node.decode) {
                node.decode().catch(function() {}).then(finish);
                return;
            }

            finish();
        };

        fullImage
            .off('.mafFull')
            .one('load.mafFull', reveal)
            .one('error.mafFull', function() {
                if (lightbox.data('mafFullUrl') === url) {
                    if (fallbackUrl && fallbackUrl !== url && !lightbox.data('mafTriedFallback')) {
                        lightbox
                            .data('mafTriedFallback', true)
                            .data('mafFullUrl', fallbackUrl);
                        revealFullLightboxImage(lightbox, fallbackUrl, title, '');
                        return;
                    }
                    lightbox.removeClass('is-loading');
                }
            })
            .attr({
                src: url,
                alt: title || ''
            });

        if (fullImage[0] && fullImage[0].complete && fullImage[0].naturalWidth) {
            reveal();
        }
    }

    function canWarmLightboxImage(url) {
        var connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (connection && (connection.saveData || /2g/.test(connection.effectiveType || ''))) {
            return false;
        }

        return /\.webp(?:$|\?)/i.test(url || '');
    }

    function scheduleWarmFirstLightboxImage(feed) {
        var link = feed.find('[data-maf-lightbox]').first();
        var url = link.length ? getLightboxFullUrl(link) : '';
        if (!url || !canWarmLightboxImage(url) || feed.data('mafWarmUrl') === url) {
            return;
        }

        feed.data('mafWarmUrl', url);
        var warm = function() {
            preloadLightboxImage(url, 'low');
        };

        if ('requestIdleCallback' in window) {
            window.requestIdleCallback(warm, { timeout: 2500 });
            return;
        }

        window.setTimeout(warm, 1400);
    }

    function ensureLightbox() {
        var lightbox = $('.maf-lightbox');
        if (lightbox.length) {
            return lightbox;
        }

        lightbox = $(
            '<div class="maf-lightbox" aria-hidden="true">' +
                '<button type="button" class="maf-lightbox-close" aria-label="Закрыть">×</button>' +
                '<figure class="maf-lightbox-figure">' +
                    '<div class="maf-lightbox-stage">' +
                        '<img class="maf-lightbox-image maf-lightbox-preview" alt="">' +
                        '<img class="maf-lightbox-image maf-lightbox-full" alt="">' +
                    '</div>' +
                    '<figcaption class="maf-lightbox-caption"></figcaption>' +
                '</figure>' +
            '</div>'
        );

        $('body').append(lightbox);
        return lightbox;
    }

    function openLightbox(url, title, previewUrl, fallbackUrl) {
        var lightbox = ensureLightbox();
        var previewImage = lightbox.find('.maf-lightbox-preview');
        var fullImage = lightbox.find('.maf-lightbox-full');

        fullImage.off('.mafFull').removeAttr('src').attr('alt', title || '');
        previewImage.attr({
            src: previewUrl || url,
            alt: title || ''
        });
        lightbox.find('.maf-lightbox-caption').text(title || '');
        lightbox
            .data('mafFullUrl', url)
            .removeData('mafTriedFallback')
            .attr('aria-hidden', 'false')
            .removeClass('has-full')
            .addClass('is-open is-loading');
        $('body').addClass('maf-lightbox-open');

        revealFullLightboxImage(lightbox, url, title, fallbackUrl);
    }

    function closeLightbox() {
        var lightbox = $('.maf-lightbox');
        if (!lightbox.length) {
            return;
        }

        lightbox
            .attr('aria-hidden', 'true')
            .removeClass('is-open is-loading has-full')
            .removeData('mafFullUrl')
            .removeData('mafTriedFallback');
        lightbox.find('.maf-lightbox-image').off('.mafFull').removeAttr('src');
        $('body').removeClass('maf-lightbox-open');
    }

    $(document).on('submit', '.maf-filters', function(event) {
        event.preventDefault();
        scheduleApply($(this), 0);
    });

    $(document).on('change', '.maf-filters input[type="radio"], .maf-filters select', function() {
        scheduleApply($(this).closest('.maf-filters'), 80);
    });

    $(document).on('input', '.maf-filters input[type="search"]', function() {
        scheduleApply($(this).closest('.maf-filters'), 450);
    });


    $(document).on('click', '[data-maf-reset]', function() {
        var form = $(this).closest('.maf-filters');
        form.find('input[type="search"]').val('');
        ['arena_class', 'arena_period', 'arena_record'].forEach(function(name) {
            var value = defaultFor(form, name);
            form.find('input[type="radio"][name="' + name + '"]').each(function() {
                this.checked = this.value === value;
            });
        });
        form.find('select[name="arena_hero_class"]').val(defaultFor(form, 'arena_hero_class'));
        form.find('select[name="arena_sort"]').val(defaultFor(form, 'arena_sort') || 'date');
        form.find('input[name="arena_class"]:checked').trigger('focus');
        scheduleApply(form, 0);
    });

    $(document).on('click', '.maf-page-btn', function(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || (typeof event.button === 'number' && event.button !== 0)) {
            return;
        }
        var button = $(this);
        if (button.prop('disabled') || button.attr('aria-current') === 'page') {
            event.preventDefault();
            return;
        }

        event.preventDefault();
        var feed = button.closest('.maf-arena-feed');
        var page = parseInt(button.data('page'), 10) || 1;
        feed.find('[data-maf-page]').val(page);
        loadFeed(feed, true);
    });

    window.addEventListener('popstate', function() {
        var params = new URLSearchParams(window.location.search);
        $('.maf-arena-feed').each(function() {
            var feed = $(this);
            var form = feed.find('[data-maf-filters]');
            if (!form.length) {
                return;
            }
            ['arena_class', 'arena_period', 'arena_record'].forEach(function(name) {
                var value = params.get(name);
                if (value === null) {
                    value = defaultFor(form, name);
                }
                form.find('input[type="radio"][name="' + name + '"]').each(function() {
                    this.checked = this.value === value;
                });
            });
            form.find('select[name="arena_hero_class"]').val(params.get('arena_hero_class') || defaultFor(form, 'arena_hero_class'));
            form.find('select[name="arena_sort"]').val(params.get('arena_sort') || defaultFor(form, 'arena_sort') || 'date');
            form.find('input[name="arena_search"]').val(params.get('arena_search') || '');
            var page = parseInt(params.get('arena_page'), 10) || 1;
            form.find('[data-maf-page]').val(String(page));
            loadFeed(feed, false);
        });
    });

    $(document).on('click', '[data-maf-lightbox]', function(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.which === 2) {
            return;
        }

        event.preventDefault();
        var link = $(this);
        // The "Открыть колоду" button has no image of its own: reuse the card preview.
        var img = link.find('img');
        if (!img.length) {
            img = link.closest('[data-maf-card]').find('.maf-image-link img');
        }
        openLightbox(
            getLightboxFullUrl(link),
            link.data('title') || img.attr('alt') || '',
            img.prop('currentSrc') || img.attr('src') || '',
            link.attr('href') || ''
        );
    });

    $(document).on('mouseenter focus pointerdown touchstart', '[data-maf-lightbox]', function() {
        preloadLightboxImage(getLightboxFullUrl($(this)), 'high');
    });

    $(function() {
        $('.maf-arena-feed').each(function() {
            applyRelativeTimes($(this));
            scheduleWarmFirstLightboxImage($(this));
        });
    });

    $(document).on('click', '.maf-lightbox', function(event) {
        if ($(event.target).is('.maf-lightbox, .maf-lightbox-close')) {
            closeLightbox();
        }
    });

    $(document).on('keyup', function(event) {
        if (event.key === 'Escape') {
            closeLightbox();
        }
    });

    $(document).on('click', '.maf-star', function() {
        var button = $(this);
        var card = button.closest('[data-maf-card]');
        var config = getConfig();
        var rating = parseInt(button.data('rating'), 10) || 0;
        var hash = card.data('hash');

        if (!config.ajaxurl || !hash || rating < 1 || rating > 5 || card.hasClass('is-rating')) {
            return;
        }

        card.addClass('is-rating');

        $.ajax({
            url: config.ajaxurl,
            method: 'POST',
            data: {
                action: config.rateAction || 'manacost_arena_rate',
                nonce: config.nonce,
                hash: hash,
                rating: rating
            }
        }).done(function(response) {
            if (!response || !response.success || !response.data) {
                return;
            }
            updateStars(
                card,
                parseInt(response.data.user_rating, 10) || rating,
                parseFloat(response.data.rating_avg) || 0,
                parseInt(response.data.rating_count, 10) || 0,
                response.data.rating_text || ''
            );
        }).always(function() {
            card.removeClass('is-rating');
        });
    });
})(jQuery);
