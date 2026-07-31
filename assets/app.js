/* Alba Matches Generator - App JS */
(function($) {
    'use strict';

    const IMG_BASE = 'https://imgs.ysscores.com/teams/150/';
    let allMatches = [];
    let savedScrollY = null;
    let pendingNotice  = null;

    // ── قوائم القنوات والمعلقين المحفوظة مسبقاً ──
    let knownChannels     = [];
    let knownCommentators = [];

    function loadChannelList() {
        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_get_channel_list', nonce: albaMG.nonce },
            success(res) {
                if (res.success) {
                    knownChannels     = res.data.channels     || [];
                    knownCommentators = res.data.commentators || [];
                }
            }
        });
    }
    loadChannelList();

    function getDateInput() { return $('#match-date').val(); }

    function shiftDate(days) {
        const d = new Date($('#match-date').val());
        d.setDate(d.getDate() + days);
        $('#match-date').val([d.getFullYear(), String(d.getMonth()+1).padStart(2,'0'), String(d.getDate()).padStart(2,'0')].join('-'));
    }

    $('#btn-yesterday').on('click', () => { shiftDate(-1); fetchMatches(); });
    $('#btn-tomorrow').on('click',  () => { shiftDate(1);  fetchMatches(); });
    $('#match-date').on('change', fetchMatches);
    $('#btn-fetch').on('click', fetchMatches);

    $('#btn-force-fetch').on('click', () => fetchMatches(true));

    function fetchMatches(force = false, preserveScroll = false) {
        if (preserveScroll) savedScrollY = window.scrollY;
        // 365scores auto-merged server-side
        const date = getDateInput();
        setStatus('loading', force ? '⏳ جاري تحديث المباريات...' : '⏳ جاري جلب مباريات ' + date + '...');
        $('#btn-fetch').addClass('loading');
        if (!preserveScroll) {
            $('#alba-mg-results').hide();
            $('#alba-mg-publish-log').hide();
        }
        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_fetch', nonce: albaMG.nonce, date, force: force ? 1 : 0 },
            success(res) {
                $('#btn-fetch').removeClass('loading');
                if (!res.success) { setStatus('error', '❌ ' + res.data); return; }
                allMatches = res.data;
                // 365scores matches are now auto-merged server-side
                // Mark them with source badge if needed
                allMatches.forEach(m => {
                    if (m._source === '365scores') m._sourceLabel = '365scores';
                });
                renderMatches(allMatches);
                const total = allMatches.length;
                const exists = allMatches.filter(m => m.already_published).length;
                setStatus('success', '✅ تم جلب ' + total + ' مباراة' + (exists ? ' | ' + exists + ' منشورة' : ''));
                $('#alba-mg-results').show();

                // Restore scroll position after DOM update
                if (savedScrollY !== null) {
                    const sy = savedScrollY;
                    savedScrollY = null;
                    requestAnimationFrame(() => window.scrollTo({ top: sy, behavior: 'instant' }));
                }

                // Show pending notice above table
                if (pendingNotice) {
                    showNotice(pendingNotice);
                    pendingNotice = null;
                }
            },
            error() { $('#btn-fetch').removeClass('loading'); setStatus('error', '❌ خطأ في الاتصال'); }
        });
    }

    function getLiveStatus(match) {
        // If detail API told us explicitly
        if (match.event_status === 'postponed') return 'postponed';
        if (match.event_status === 'ended') return 'ended';
        if (match.event_status === 'live') return 'live';
        if (match.live !== 1) return 'none';
        if (!match.match_timestamp) return 'live';
        const now = Math.floor(Date.now() / 1000);
        const diff = now - match.match_timestamp;
        if (diff < 0) return 'none';           // hasn't started yet
        if (diff < 135 * 60) return 'live';    // within 135 min window
        return 'postponed';                     // live=1 but too long ago
    }

    function formatTime(timeStr) {
        if (!timeStr) return '--:--';
        return timeStr.substring(0, 5);
    }

    function renderMatches(matches) {
        const tbody = $('#matches-tbody').empty();
        let lastLeague = '';
        let existsCount = 0;

        matches.forEach((match, idx) => {
            const home   = match.home_team;
            const away   = match.away_team;
            const league = match.championship;
            const exists = match.already_published;
            const liveStatus = getLiveStatus(match);
            if (exists) existsCount++;

            const time = formatTime(match.match_time);
            const date = match.match_date ? match.match_date : '';
            const is365  = match._source === '365scores';
            const logoFn = (imgUrl) => {
                if (!imgUrl) return '🛡️';
                const src = is365 ? imgUrl : IMG_BASE + imgUrl; // 365scores returns full URL
                return `<img src="${src}" alt="" onerror="this.style.display='none'">`;
            };
            const homeLogo = logoFn(home.image);
            const awayLogo = logoFn(away.image);

            // League name overrides
            const leagueNameOverrides = { 77059: 'كأس العالم 2026™' };
            if (league.id && leagueNameOverrides[league.id]) league.title = leagueNameOverrides[league.id];

            // League separator
            if (league.title !== lastLeague) {
                lastLeague = league.title;
                const sourceBadge = is365 ? ' <span style="background:#1e40af;color:#bfdbfe;font-size:.68em;padding:2px 7px;border-radius:20px;font-weight:700;vertical-align:middle;">🌐 365scores</span>' : '';
                tbody.append(`<tr class="league-row"><td colspan="7"><span class="league-sep-title">🏆 ${league.title}${sourceBadge}</span></td></tr>`);
            }

            // Status badge
            let statusBadge = '';
            if (liveStatus === 'live')           statusBadge = '<span class="tbl-badge live">🔴 جارية الآن</span>';
            else if (liveStatus === 'ended')     statusBadge = '<span class="tbl-badge ended">✅ انتهت</span>';
            else if (liveStatus === 'postponed') statusBadge = '<span class="tbl-badge postponed">⚫ تأجلت</span>';
            else                                 statusBadge = '<span class="tbl-badge upcoming">🕐 لم تبدأ</span>';

            // Show score for ALL matches
            const scoreHtml = `<div class="tbl-score-box${liveStatus==='live'?' score-live':''}"><span>${match.home_scores ?? 0}</span><span class="score-dash">-</span><span>${match.away_scores ?? 0}</span></div>`;

            const channel     = match.channel_name || '';
            const commentator = match.commentator  || '';
            const channelHtml = `<span class="tbl-meta-val tbl-editable" data-field="channel_name" data-idx="${idx}" title="انقر للتعديل">${channel ? '📺 ' + channel : '<span class="tbl-meta-muted">— انقر للتعديل</span>'}</span>`;
            const commHtml    = `<span class="tbl-meta-val tbl-editable" data-field="commentator" data-idx="${idx}" title="انقر للتعديل">${commentator ? '🎙️ ' + commentator : '<span class="tbl-meta-muted">— انقر للتعديل</span>'}</span>`;

            // Action buttons
            let actions = '';
            if (exists) {
                actions = `<button class="tbl-btn tbl-btn-update btn-update-match" data-match-id="${match.match_id}" data-post-id="${match.post_id}" title="تحديث">🔄</button> `
                        + `<button class="tbl-btn tbl-btn-edit btn-edit-meta" data-post-id="${match.post_id}" data-match-id="${match.match_id}" data-alt-url="${match.alt_url||''}" title="تعديل الرابط البديل">✏️</button>`;
                if (match.post_url) actions += ` <a href="${match.post_url}" class="tbl-btn tbl-btn-view" target="_blank" title="عرض المقالة">🔗</a>`;
            } else {
                actions = `<button class="tbl-btn tbl-btn-publish btn-publish-single" data-idx="${idx}">📤 نشر</button>`;
            }

            const checkbox = !exists
                ? `<input type="checkbox" class="match-checkbox" data-idx="${idx}">`
                : `<span class="tbl-check-published">✓</span>`;

            const rowClass  = exists ? 'row-published' : 'row-new';
            const liveClass = liveStatus === 'live' ? ' row-live' : '';

            tbody.append(`
                <tr class="match-row ${rowClass}${liveClass}" data-idx="${idx}">
                    <td class="col-check">${checkbox}</td>
                    <td class="col-teams">
                        <div class="tbl-teams">
                            <div class="tbl-team home">
                                <span class="tbl-name">${home.title}</span>
                                <span class="tbl-logo">${homeLogo}</span>
                            </div>
                            <div class="tbl-score-wrap">${scoreHtml}</div>
                            <div class="tbl-team away">
                                <span class="tbl-logo">${awayLogo}</span>
                                <span class="tbl-name">${away.title}</span>
                            </div>
                        </div>
                    </td>
                    <td class="col-time">
                        <div class="tbl-time-val">${time}</div>
                        <div class="tbl-date-val">${date}</div>
                    </td>
                    <td class="col-channel">${channelHtml}</td>
                    <td class="col-comm">${commHtml}</td>
                    <td class="col-status">${statusBadge}</td>
                    <td class="col-actions">${actions}</td>
                </tr>
            `);
        });

        $('#results-count').text('📋 ' + matches.length + ' مباراة');
        existsCount > 0 ? $('#existing-count').text(existsCount + ' منشورة').show() : $('#existing-count').hide();
        updatePublishBtn();
    }

    $(document).on('change', '.match-checkbox', function() {
        $(this).closest('tr').toggleClass('selected', $(this).is(':checked'));
        updatePublishBtn();
    });

    $(document).on('click', '.btn-publish-single', function(e) {
        e.stopPropagation();
        const idx = $(this).data('idx');
        const match = allMatches[idx];
        if (!match) return;
        if (!confirm('نشر مباراة ' + match.home_team.title + ' vs ' + match.away_team.title + '؟')) return;
        const btn = $(this).prop('disabled', true).text('⏳');
        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_publish', nonce: albaMG.nonce, matches: JSON.stringify([match]) },
            success(res) {
                if (res.success) {
                    setStatus('success', '✅ تم النشر');
                    const title = match.home_team.title + ' vs ' + match.away_team.title;
                    pendingNotice = '✅ تم إضافة مباراة: ' + title;
                    // Update external365Matches publish status so it survives fetchMatches refresh
                    const published = Array.isArray(res.data) ? res.data : [];
                    published.forEach(function(r) {
                        const mid = String(r.match_id);
                        const ext = external365Matches.find(m => String(m._365_game_id) === mid || m.match_id === '365_' + mid);
                        if (ext) {
                            ext.already_published = true;
                            ext.post_id  = r.post_id  || null;
                            ext.post_url = r.view_url || null;
                        }
                    });
                    fetchMatches(false, true);
                }
                else { btn.prop('disabled', false).text('📤 نشر'); setStatus('error', '❌ ' + res.data); }
            },
            error() { btn.prop('disabled', false).text('📤 نشر'); }
        });
    });

    $(document).on('click', '.btn-update-match', function(e) {
        e.stopPropagation();
        const matchId = $(this).data('match-id');
        const $btn    = $(this).prop('disabled', true).text('⏳');

        // Grab the row reference NOW (before any DOM refresh)
        const $row = $btn.closest('tr.match-row');

        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_update_single', nonce: albaMG.nonce, match_id: matchId },
            success(res) {
                $btn.prop('disabled', false).text('🔄');
                if (res.success) {
                    // ✅ Visual row overlay — replaces the plain text notice
                    const label = 'تم التحديث ✓';
                    showRowUpdateEffect(matchId, label);

                    // Update status bar quietly (no page reload, no pendingNotice)
                    setStatus('success', '✅ ' + res.data.score + ' | ' + res.data.status);

                    // Refresh matches in the background while keeping scroll position;
                    // the overlay will still be visible on the refreshed row
                    fetchMatches(false, true);
                }
                else setStatus('error', '❌ ' + res.data);
            },
            error() { $btn.prop('disabled', false).text('🔄'); }
        });
    });

    $(document).on('click', '.btn-edit-meta', function(e) {
        e.stopPropagation();
        $('#meta-post-id').val($(this).data('post-id'));
        $('#meta-match-id').val($(this).data('match-id') || '');
        $('#meta-alt-url').val($(this).data('alt-url') || '');
        $('#alba-meta-modal').fadeIn(200);
    });
    $('#btn-modal-close, #btn-modal-cancel').on('click', () => $('#alba-meta-modal').fadeOut(200));
    $('#alba-meta-modal').on('click', function(e) { if ($(e.target).is('#alba-meta-modal')) $(this).fadeOut(200); });
    $('#btn-save-meta').on('click', function() {
        const postId   = $('#meta-post-id').val();
        const matchId  = $('#meta-match-id').val();
        if (!postId) return;
        $(this).prop('disabled', true).text('⏳');
        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_update_meta', nonce: albaMG.nonce, post_id: postId, match_id: matchId, alt_url: $('#meta-alt-url').val() },
            success(res) {
                $('#btn-save-meta').prop('disabled', false).text('💾 حفظ');
                if (res.success) {
                    $('#alba-meta-modal').fadeOut(200);
                    setStatus('success', '✅ تم حفظ الرابط البديل' + (res.data.score ? ' | ' + res.data.score : ''));
                    pendingNotice = '✅ تم حفظ الرابط البديل وتحديث المباراة';
                    fetchMatches(false, true);
                }
                else alert('خطأ: ' + res.data);
            },
            error() { $('#btn-save-meta').prop('disabled', false).text('💾 حفظ'); }
        });
    });

    // ── تعديل القناة/المعلق مباشرة من الجدول ──
    $(document).on('click', '.tbl-editable', function(e) {
        e.stopPropagation();
        if ($(this).find('input,select').length) return; // already editing

        const $span  = $(this);
        const field  = $span.data('field');
        const idx    = parseInt($span.data('idx'));
        const match  = allMatches[idx];
        if (!match) return;

        const currentVal = field === 'channel_name' ? (match.channel_name || '') : (match.commentator || '');
        const listId     = field === 'channel_name' ? 'alba-channels-list' : 'alba-commentators-list';
        const listItems  = field === 'channel_name' ? knownChannels : knownCommentators;

        // Build datalist if not exists
        if (!$('#' + listId).length) {
            const opts = listItems.map(v => `<option value="${$('<div>').text(v).html()}"></option>`).join('');
            $('body').append(`<datalist id="${listId}">${opts}</datalist>`);
        }

        const $input = $(`<input type="text" class="tbl-inline-input" list="${listId}" value="" autocomplete="off" placeholder="اكتب أو اختر..." />`);
        $span.html($input);
        $input.val(currentVal).focus().select();

        function saveEdit() {
            const newVal = $input.val().trim();
            if (field === 'channel_name') {
                allMatches[idx].channel_name = newVal;
                allMatches[idx].channel      = newVal; // alias used by PHP publish handler
                $span.html(newVal ? `📺 ${newVal}` : '<span class="tbl-meta-muted">— انقر للتعديل</span>');
                // Also add to known list if new
                if (newVal && !knownChannels.includes(newVal)) {
                    knownChannels.push(newVal);
                    $('#' + listId).append(`<option value="${$('<div>').text(newVal).html()}"></option>`);
                }
            } else {
                allMatches[idx].commentator = newVal;
                $span.html(newVal ? `🎙️ ${newVal}` : '<span class="tbl-meta-muted">— انقر للتعديل</span>');
                if (newVal && !knownCommentators.includes(newVal)) {
                    knownCommentators.push(newVal);
                    $('#' + listId).append(`<option value="${$('<div>').text(newVal).html()}"></option>`);
                }
            }
        }

        let saved = false;
        function doSave() {
            if (saved) return;
            saved = true;
            saveEdit();
        }
        $input.on('blur', doSave);
        $input.on('keydown', function(e) {
            if (e.key === 'Enter') { e.preventDefault(); doSave(); }
            if (e.key === 'Escape') {
                saved = true; // prevent blur from saving
                $input.off('blur');
                const oldVal = field === 'channel_name' ? (match.channel_name || '') : (match.commentator || '');
                $span.html(oldVal ? (field === 'channel_name' ? `📺 ${oldVal}` : `🎙️ ${oldVal}`) : '<span class="tbl-meta-muted">— انقر للتعديل</span>');
            }
        });
    });

    $('#btn-select-all').on('click', () => { $('.match-checkbox').prop('checked', true); $('.match-row.row-new').addClass('selected'); updatePublishBtn(); });
    $('#btn-deselect-all').on('click', () => { $('.match-checkbox').prop('checked', false); $('.match-row').removeClass('selected'); updatePublishBtn(); });

    function updatePublishBtn() {
        const count = $('.match-checkbox:checked').length;
        $('#btn-publish').html('🚀 نشر ' + (count > 0 ? '(' + count + ')' : 'المحدد')).prop('disabled', count === 0).css('opacity', count === 0 ? '0.5' : '1');
    }

    $('#btn-publish').on('click', function() {
        const selected = [];
        $('.match-checkbox:checked').each(function() {
            const m = allMatches[parseInt($(this).data('idx'))];
            if (m) selected.push(m);
        });
        if (!selected.length) { alert('اختر مباراة واحدة على الأقل'); return; }
        if (!confirm('نشر ' + selected.length + ' مقالة؟')) return;
        setStatus('loading', '⏳ جاري النشر...');
        $(this).prop('disabled', true);
        $.ajax({
            url: albaMG.ajax_url, method: 'POST',
            data: { action: 'alba_mg_publish', nonce: albaMG.nonce, matches: JSON.stringify(selected) },
            success(res) {
                $('#btn-publish').prop('disabled', false);
                if (!res.success) { setStatus('error', '❌ ' + res.data); return; }
                const s = res.data.filter(r => r.status === 'success').length;
                const u = res.data.filter(r => r.status === 'updated').length;
                const e = res.data.filter(r => r.status === 'error').length;
                const msg = `✅ نُشر: ${s}${u?' | محدّث: '+u:''}${e?' | أخطاء: '+e:''}`;
                setStatus('success', msg);
                pendingNotice = msg;
                // Update external365Matches publish status so they survive fetchMatches refresh
                res.data.forEach(function(r) {
                    const mid = String(r.match_id);
                    const ext = external365Matches.find(m => String(m._365_game_id) === mid || m.match_id === '365_' + mid);
                    if (ext) {
                        ext.already_published = true;
                        ext.post_id  = r.post_id  || null;
                        ext.post_url = r.view_url || null;
                    }
                });
                fetchMatches(false, true);
            },
            error() { $('#btn-publish').prop('disabled', false); setStatus('error', '❌ خطأ'); }
        });
    });

    /**
     * showRowUpdateEffect — visual overlay feedback on a single match row.
     * @param {string} matchId  - the data-match-id of the updated row
     * @param {string} [label]  - optional override text (default: "تم التحديث ✓")
     */
    function showRowUpdateEffect(matchId, label) {
        label = label || 'تم التحديث ✓';

        const $row = $('[data-match-id="' + matchId + '"]').closest('tr.match-row');
        if (!$row.length) return;

        // Cancel any in-flight timers for this row
        const timers = $row.data('_updateTimers');
        if (timers) {
            clearTimeout(timers.fadeOut);
            clearTimeout(timers.cleanup);
        }

        // Hard-reset
        $row.removeClass('row-updating row-update-done');
        $row.find('.row-update-overlay').remove();
        void $row[0].offsetHeight;

        // Inject fresh overlay
        const $overlay = $(
            '<div class="row-update-overlay">' +
            '<span class="row-update-label">' + label + '</span>' +
            '</div>'
        );
        $row.append($overlay);
        void $overlay[0].offsetHeight;

        // Phase 1: fade in + hold (transition:none via .row-updating locks opacity at 1)
        $row.addClass('row-updating');

        // Phase 2: after 3 s, remove hold → add fade class → 0.5 s CSS fade-out
        const t1 = setTimeout(function () {
            $row.removeClass('row-updating');
            void $overlay[0].offsetHeight;
            $overlay.addClass('row-update-fade');

            // Phase 3: after fade completes, clean up
            const t2 = setTimeout(function () {
                $overlay.remove();
                $row.removeClass('row-update-done');
                $row.removeData('_updateTimers');
            }, 520);

            $row.data('_updateTimers', { fadeOut: null, cleanup: t2 });
        }, 3000);

        $row.data('_updateTimers', { fadeOut: t1, cleanup: null });
    }

    function showNotice(msg) {
        $('.alba-action-notice').remove(); // remove any old ones
        const $n = $('<div class="alba-action-notice">' + msg + '</div>');
        $('#alba-mg-results').prepend($n);
        setTimeout(() => $n.addClass('fade-out'), 4000);
        setTimeout(() => $n.remove(), 4700);
    }

    function setStatus(type, msg) { $('#alba-mg-status').removeClass('loading success error').addClass(type).html(msg).show(); }

    // ── 365Scores: auto-merged server-side, no manual fetch needed ──────────
    // external365Matches kept for publish-status update after actions
    let external365Matches = [];

    fetchMatches();
})(jQuery);
