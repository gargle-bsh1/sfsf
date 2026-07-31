/* Alba Match Tabs — Vanilla JS */
(function () {
    'use strict';
    var cfg = window.albaFrontend;
    if (!cfg) return;

    var postId  = cfg.post_id  || 0;
    var matchId = cfg.match_id || 0;

    document.addEventListener('DOMContentLoaded', function () {
        initTabs();
        if (document.getElementById('alba-events-wrap')) loadSection('events');
        if (document.getElementById('alba-lineup-wrap')) loadSection('lineup');
    });

    /* ── Tabs ─────────────────────────────────────────────── */
    function initTabs() {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.alba-tab-btn');
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();

            var key = btn.getAttribute('data-tab');
            document.querySelectorAll('.alba-tab-btn').forEach(function (b) {
                b.classList.remove('alba-tab-active');
                b.setAttribute('aria-selected', 'false');
            });
            btn.classList.add('alba-tab-active');
            btn.setAttribute('aria-selected', 'true');

            document.querySelectorAll('.alba-tab-panel').forEach(function (panel) {
                if (panel.getAttribute('data-panel') === key) {
                    panel.classList.add('alba-panel-active');
                    panel.style.display = '';
                } else {
                    panel.classList.remove('alba-panel-active');
                    panel.style.display = 'none';
                }
            });
        }, true);
    }

    /* ── AJAX ─────────────────────────────────────────────── */
    function loadSection(key) {
        var wrap   = document.getElementById(key === 'events' ? 'alba-events-wrap' : 'alba-lineup-wrap');
        var action = key === 'events' ? 'alba_mg_match_events' : 'alba_mg_match_lineup';
        if (!wrap || !matchId) return;

        var body = 'action=' + action
            + '&nonce='    + encodeURIComponent(cfg.nonce)
            + '&post_id='  + postId
            + '&match_id=' + matchId;

        var xhr = new XMLHttpRequest();
        xhr.open('POST', cfg.ajax_url, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            if (xhr.status !== 200) { wrap.innerHTML = empty('خطأ HTTP: ' + xhr.status); return; }
            var r;
            try { r = JSON.parse(xhr.responseText); } catch(e) { wrap.innerHTML = empty('خطأ في البيانات.'); return; }
            if (!r.success) { wrap.innerHTML = empty('تعذّر الجلب.'); return; }

            var d   = r.data;
            var out = '';
            if (key === 'events') {
                out = (d.has_data && d.events && d.events.length) ? renderEvents(d.events) : empty('لا توجد أحداث مسجلة حتى الآن.');
            } else {
                out = d.has_data ? renderLineup(d) : empty('التشكيلة غير متاحة بعد.');
            }
            wrap.style.opacity = '0';
            wrap.innerHTML = out;
            fadeIn(wrap);

            // ── Save HTML snapshot to post_meta for permanent storage ──
            if (postId && out && !out.includes('alba-section-empty')) {
                saveHtmlSnapshot(key, out);
            }
        };
        xhr.send(body);
    }

    // Save rendered HTML to wp_postmeta via AJAX
    function saveHtmlSnapshot(section, html) {
        var body = 'action=alba_mg_save_html_snapshot'
            + '&nonce='   + encodeURIComponent(cfg.nonce)
            + '&post_id=' + postId
            + '&section=' + encodeURIComponent(section)
            + '&html='    + encodeURIComponent(html);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', cfg.ajax_url, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.send(body);
        // Fire-and-forget — no need to handle response
    }

    /* ── Events renderer ──────────────────────────────────── */
    // Map status codes → icon + label
    var statusIcons = {
        goal        : { icon: '⚽', label: 'هدف' },
        goal_own    : { icon: '⚽🔴', label: 'هدف عكسي' },
        yellow      : { icon: '🟨', label: 'بطاقة صفراء' },
        yellow_red  : { icon: '🟥', label: 'بطاقة حمراء' },
        red         : { icon: '🟥', label: 'بطاقة حمراء' },
        substitution: { icon: '🔄', label: 'تبديل' },
        miss        : { icon: '🎯', label: 'فرصة ضائعة' },
        post        : { icon: '🏃', label: 'في العارضة' },
        other       : { icon: '•',  label: '' }
    };

    function renderEvents(events) {
        var html = '<ul class="alba-events-list">';
        events.forEach(function (ev) {
            var meta = statusIcons[ev.type] || statusIcons.other;
            var side = ev.team === 'away' ? ' alba-ev-away' : ' alba-ev-home';

            var min = ev.minute
                ? '<span class="alba-ev-min">' + esc(ev.minute) + '\'</span>'
                : '';

            // Primary player
            var player = ev.player
                ? '<span class="alba-ev-player">' + esc(ev.player) + '</span>'
                : (ev.event_name ? '<span class="alba-ev-player">' + esc(ev.event_name) + '</span>' : '');

            // Secondary: assist or subbed-off player
            var secondary = '';
            if (ev.player_secondary) {
                if (ev.type === 'substitution') {
                    secondary = '<span class="alba-ev-secondary">← ' + esc(ev.player_secondary) + '</span>';
                } else {
                    secondary = '<span class="alba-ev-secondary">🅰 ' + esc(ev.player_secondary) + '</span>';
                }
            }

            html += '<li class="alba-event-item' + side + '">'
                  + '<span class="alba-ev-icon" title="' + esc(meta.label) + '">' + meta.icon + '</span>'
                  + '<span class="alba-ev-body">' + min + '<span class="alba-ev-names">' + player + secondary + '</span></span>'
                  + '</li>';
        });
        return html + '</ul>';
    }


    /* ── Lineup renderer (tactical pitch) ────────────────── */
    function renderLineup(d) {
        var home = (d.home_players || []).filter(function(p){ return !p.is_sub; });
        var away = (d.away_players || []).filter(function(p){ return !p.is_sub; });
        var homeSubs = (d.home_players || []).filter(function(p){ return p.is_sub; });
        var awaySubs = (d.away_players || []).filter(function(p){ return p.is_sub; });
        if (!home.length && !away.length) return empty('\u0627\u0644\u062a\u0634\u0643\u064a\u0644\u0629 \u063a\u064a\u0631 \u0645\u062a\u0627\u062d\u0629.');

        var hn = esc(d.home_team_name || '\u0627\u0644\u0641\u0631\u064a\u0642 \u0627\u0644\u0623\u0648\u0644');
        var an = esc(d.away_team_name || '\u0627\u0644\u0641\u0631\u064a\u0642 \u0627\u0644\u062b\u0627\u0646\u064a');
        var hf = d.home_formation || '';
        var af = d.away_formation || '';
        var hc = d.home_coach || '';
        var ac = d.away_coach || '';

        function shortName(name) {
            var parts = (name || '').trim().split(/\s+/);
            var s = parts.length >= 2 ? parts[0] + ' ' + parts[parts.length - 1] : (name || '');
            return s.length > 14 ? s.substring(0, 13) + '.' : s;
        }

        /* ── Landscape pitch (desktop): horizontal, home=right away=left ── */
        function buildLandscapeSVG(hPos, aPos) {
            var W = 760, H = 460;
            var px1 = 16, px2 = 744, py1 = 18, py2 = 442;
            var midX = (px1 + px2) / 2, midY = (py1 + py2) / 2;
            var boxH = 140, boxW = 58, penH = 65, penW = 24;
            var boxY = midY - boxH / 2, penY = midY - penH / 2;

            function dot(x, y, p, col, glow) {
                var num = esc(String(p.number || ''));
                var name = esc(shortName(p.name || ''));
                var cap = p.captain ? ' \u00a9' : '';
                var nw = Math.min(name.length * 6.2 + 10, 78);
                var nx = x - nw / 2, ny = y + 21;
                return '<circle cx="' + x + '" cy="' + y + '" r="20" fill="' + glow + '" opacity="0.25"/>'
                     + '<circle cx="' + x + '" cy="' + y + '" r="16" fill="' + col + '" stroke="#fff" stroke-width="2"/>'
                     + '<text x="' + x + '" y="' + (y + 5) + '" text-anchor="middle" fill="#fff" font-size="12" font-weight="700" font-family="Arial,sans-serif">' + num + '</text>'
                     + '<rect x="' + nx + '" y="' + ny + '" width="' + nw + '" height="14" rx="3" fill="rgba(0,0,0,0.6)"/>'
                     + '<text x="' + x + '" y="' + (ny + 10) + '" text-anchor="middle" fill="#fff" font-size="10" font-family="Arial,sans-serif">' + name + cap + '</text>';
            }

            var stripes = '';
            for (var sx = px1; sx < px2; sx += 30) stripes += '<rect x="' + sx + '" y="' + py1 + '" width="15" height="' + (py2-py1) + '" fill="rgba(255,255,255,0.022)"/>';

            var svg = '<defs>'
                + '<linearGradient id="albaG" x1="0" y1="0" x2="1" y2="0"><stop offset="0%" stop-color="#1f5c29"/><stop offset="50%" stop-color="#287833"/><stop offset="100%" stop-color="#1f5c29"/></linearGradient>'
                + '<linearGradient id="albaGH" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="rgba(255,255,255,0.04)"/><stop offset="100%" stop-color="rgba(0,0,0,0.1)"/></linearGradient>'
                + '</defs>'
                + '<rect x="' + px1 + '" y="' + py1 + '" width="' + (px2-px1) + '" height="' + (py2-py1) + '" rx="8" fill="url(#albaG)"/>'
                + stripes
                + '<rect x="' + px1 + '" y="' + py1 + '" width="' + (px2-px1) + '" height="' + (py2-py1) + '" rx="8" fill="url(#albaGH)"/>'
                + '<rect x="' + px1 + '" y="' + py1 + '" width="' + (px2-px1) + '" height="' + (py2-py1) + '" rx="8" fill="none" stroke="rgba(255,255,255,0.5)" stroke-width="1.5"/>'
                + '<line x1="' + midX + '" y1="' + py1 + '" x2="' + midX + '" y2="' + py2 + '" stroke="rgba(255,255,255,0.45)" stroke-width="1.2"/>'
                + '<circle cx="' + midX + '" cy="' + midY + '" r="46" fill="none" stroke="rgba(255,255,255,0.38)" stroke-width="1.2"/>'
                + '<circle cx="' + midX + '" cy="' + midY + '" r="4" fill="rgba(255,255,255,0.55)"/>'
                + '<rect x="' + (px2-boxW) + '" y="' + boxY + '" width="' + boxW + '" height="' + boxH + '" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>'
                + '<rect x="' + (px2-penW) + '" y="' + penY + '" width="' + penW + '" height="' + penH + '" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>'
                + '<path d="M ' + (px2-boxW) + ' ' + (midY-30) + ' Q ' + (px2-boxW-32) + ' ' + midY + ' ' + (px2-boxW) + ' ' + (midY+30) + '" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>'
                + '<rect x="' + px1 + '" y="' + boxY + '" width="' + boxW + '" height="' + boxH + '" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>'
                + '<rect x="' + px1 + '" y="' + penY + '" width="' + penW + '" height="' + penH + '" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>'
                + '<path d="M ' + (px1+boxW) + ' ' + (midY-30) + ' Q ' + (px1+boxW+32) + ' ' + midY + ' ' + (px1+boxW) + ' ' + (midY+30) + '" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>';

            hPos.forEach(function(p) { svg += dot(p.x, p.y, p.player, '#1d4ed8', '#3b82f6'); });
            aPos.forEach(function(p) { svg += dot(p.x, p.y, p.player, '#b91c1c', '#ef4444'); });

            return '<svg viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg" class="alba-pitch-svg">' + svg + '</svg>';
        }

        /* ── Portrait pitch (mobile): vertical, home=top away=bottom ── */
        function buildPortraitSVG(homeP, awayP) {
            var W = 340, H = 580;
            var px1 = 12, px2 = 328, py1 = 12, py2 = 568;
            var midX = (px1 + px2) / 2, midY = (py1 + py2) / 2;
            var boxW = 100, boxH = 44, penW = 50, penH = 20;
            var boxX = midX - boxW / 2, penX = midX - penW / 2;

            function dotV(x, y, p, col, glow) {
                var num = esc(String(p.number || ''));
                var name = esc(shortName(p.name || ''));
                var cap = p.captain ? ' \u00a9' : '';
                var nw = Math.min(name.length * 6.0 + 10, 72);
                var nx = x - nw / 2, ny = y + 19;
                return '<circle cx="' + x + '" cy="' + y + '" r="18" fill="' + glow + '" opacity="0.25"/>'
                     + '<circle cx="' + x + '" cy="' + y + '" r="14" fill="' + col + '" stroke="#fff" stroke-width="1.8"/>'
                     + '<text x="' + x + '" y="' + (y + 5) + '" text-anchor="middle" fill="#fff" font-size="11" font-weight="700" font-family="Arial,sans-serif">' + num + '</text>'
                     + '<rect x="' + nx + '" y="' + ny + '" width="' + nw + '" height="14" rx="3" fill="rgba(0,0,0,0.6)"/>'
                     + '<text x="' + x + '" y="' + (ny + 10) + '" text-anchor="middle" fill="#fff" font-size="9.5" font-family="Arial,sans-serif">' + name + cap + '</text>';
            }

            var stripes = '';
            for (var sy = py1; sy < py2; sy += 28) stripes += '<rect x="' + px1 + '" y="' + sy + '" width="' + (px2-px1) + '" height="14" fill="rgba(255,255,255,0.022)"/>';

            var svg = '<defs>'
                + '<linearGradient id="albaGV" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#1f5c29"/><stop offset="50%" stop-color="#287833"/><stop offset="100%" stop-color="#1f5c29"/></linearGradient>'
                + '</defs>'
                + '<rect x="' + px1 + '" y="' + py1 + '" width="' + (px2-px1) + '" height="' + (py2-py1) + '" rx="8" fill="url(#albaGV)"/>'
                + stripes
                + '<rect x="' + px1 + '" y="' + py1 + '" width="' + (px2-px1) + '" height="' + (py2-py1) + '" rx="8" fill="none" stroke="rgba(255,255,255,0.5)" stroke-width="1.5"/>'
                /* halfway */
                + '<line x1="' + px1 + '" y1="' + midY + '" x2="' + px2 + '" y2="' + midY + '" stroke="rgba(255,255,255,0.45)" stroke-width="1.2"/>'
                + '<circle cx="' + midX + '" cy="' + midY + '" r="38" fill="none" stroke="rgba(255,255,255,0.38)" stroke-width="1.2"/>'
                + '<circle cx="' + midX + '" cy="' + midY + '" r="3.5" fill="rgba(255,255,255,0.55)"/>'
                /* penalty top (home GK) */
                + '<rect x="' + boxX + '" y="' + py1 + '" width="' + boxW + '" height="' + boxH + '" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>'
                + '<rect x="' + penX + '" y="' + py1 + '" width="' + penW + '" height="' + penH + '" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>'
                + '<path d="M ' + midX + ' ' + (py1+boxH) + ' Q ' + midX + ' ' + (py1+boxH+28) + ' ' + midX + ' ' + (py1+boxH) + '" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="1"/>'
                /* penalty bottom (away GK) */
                + '<rect x="' + boxX + '" y="' + (py2-boxH) + '" width="' + boxW + '" height="' + boxH + '" fill="rgba(255,255,255,0.04)" stroke="rgba(255,255,255,0.4)" stroke-width="1.2"/>'
                + '<rect x="' + penX + '" y="' + (py2-penH) + '" width="' + penW + '" height="' + penH + '" fill="none" stroke="rgba(255,255,255,0.3)" stroke-width="1"/>';

            homeP.forEach(function(p) { svg += dotV(p.x, p.y, p.player, '#1d4ed8', '#3b82f6'); });
            awayP.forEach(function(p) { svg += dotV(p.x, p.y, p.player, '#b91c1c', '#ef4444'); });

            return '<svg viewBox="0 0 ' + W + ' ' + H + '" xmlns="http://www.w3.org/2000/svg" class="alba-pitch-svg">' + svg + '</svg>';
        }

        /* ── Calc positions (landscape, home=right) ── */
        function calcLandscape(players, formation, side) {
            var px1 = 16, px2 = 744, py1 = 18, py2 = 442;
            var rows = [1];
            if (formation) formation.split('-').forEach(function(n){ var v = parseInt(n); if (v > 0) rows.push(v); });
            if (rows.length === 1) {
                rows = [
                    players.filter(function(p){ return p.position === 'GK'; }).length  || 1,
                    players.filter(function(p){ return p.position === 'DEF'; }).length || 4,
                    players.filter(function(p){ return p.position === 'MID'; }).length || 3,
                    players.filter(function(p){ return p.position === 'FWD'; }).length || 3
                ];
            }
            var halfW = (px2 - px1) / 2, rowStep = halfW / rows.length, positions = [], idx = 0;
            rows.forEach(function(count, ri) {
                var dist = (ri + 0.5) * rowStep;
                var x = side === 'home' ? px2 - dist : px1 + dist;
                for (var i = 0; i < count; i++) {
                    if (idx >= players.length) break;
                    var y = py1 + ((py2 - py1) / (count + 1)) * (i + 1);
                    positions.push({ x: Math.round(x), y: Math.round(y), player: players[idx] }); idx++;
                }
            });
            return positions;
        }

        /* ── Calc positions (portrait, home=top away=bottom) ── */
        function calcPortrait(players, formation, side) {
            var W = 340, px1 = 12, px2 = 328, py1 = 12, py2 = 568;
            var midY = (py1 + py2) / 2;
            var rows = [1];
            if (formation) formation.split('-').forEach(function(n){ var v = parseInt(n); if (v > 0) rows.push(v); });
            if (rows.length === 1) {
                rows = [
                    players.filter(function(p){ return p.position === 'GK'; }).length  || 1,
                    players.filter(function(p){ return p.position === 'DEF'; }).length || 4,
                    players.filter(function(p){ return p.position === 'MID'; }).length || 3,
                    players.filter(function(p){ return p.position === 'FWD'; }).length || 3
                ];
            }
            /* home: GK at top, rows go downward toward midfield */
            /* away: GK at bottom, rows go upward toward midfield */
            var halfH = midY - py1, rowStep = halfH / rows.length, positions = [], idx = 0;
            rows.forEach(function(count, ri) {
                var dist = (ri + 0.5) * rowStep;
                var y = side === 'home' ? py1 + dist : py2 - dist;
                var midX = (px1 + px2) / 2;
                for (var i = 0; i < count; i++) {
                    if (idx >= players.length) break;
                    var x = px1 + ((px2 - px1) / (count + 1)) * (i + 1);
                    positions.push({ x: Math.round(x), y: Math.round(y), player: players[idx] }); idx++;
                }
            });
            return positions;
        }

        /* ── Subs bench under each team ── */
        function renderBench(teamName, formation, coach, subs, accentClass) {
            var fBadge = formation ? '<span class="alba-bench-form ' + accentClass + '-form">' + esc(formation) + '</span>' : '';
            var items = '';
            subs.forEach(function(p) {
                var numSpan = p.number ? '<span class="alba-sub-num">' + esc(String(p.number)) + '</span>' : '';
                items += '<span class="alba-sub-pill">' + numSpan + '<span class="alba-sub-name">' + esc(shortName(p.name || '')) + '</span></span>';
            });
            var coachLine = coach
                ? '<div class="alba-bench-coach">\ud83d\udc54 <span>' + esc(coach) + '</span></div>'
                : '';
            var subsList = items
                ? '<div class="alba-sub-pill-label">\ud83d\udd04 \u0627\u0644\u0628\u062f\u0644\u0627\u0621</div><div class="alba-subs-list">' + items + '</div>'
                : '';
            return '<div class="alba-bench-block ' + accentClass + '">'
                 + '<div class="alba-bench-header">'
                 +   '<span class="alba-bench-team-name">' + teamName + '</span>'
                 +   fBadge
                 + '</div>'
                 + subsList
                 + coachLine
                 + '</div>';
        }

        var hLandPos = calcLandscape(home, hf, 'home');
        var aLandPos = calcLandscape(away, af, 'away');
        var hPortPos = calcPortrait(home, hf, 'home');
        var aPortPos = calcPortrait(away, af, 'away');

        var landSVG = buildLandscapeSVG(hLandPos, aLandPos);
        var portSVG = buildPortraitSVG(hPortPos, aPortPos);

        var hBench = renderBench(hn, hf, hc, homeSubs, 'alba-bench-home');
        var aBench = renderBench(an, af, ac, awaySubs, 'alba-bench-away');

        /* ── Coach bar (center, desktop only) ── */
        var coachBar = (hc || ac)
            ? '<div class="alba-coach-bar">'
            + (hc ? '<span class="alba-cbar-item">\ud83d\udc54 ' + esc(hc) + '</span>' : '<span></span>')
            + '<span class="alba-cbar-sep">\u2022</span>'
            + (ac ? '<span class="alba-cbar-item">' + esc(ac) + ' \ud83d\udc54</span>' : '<span></span>')
            + '</div>'
            : '';

        var hfBadge = hf ? '<span class="alba-form-badge alba-form-home">' + esc(hf) + '</span>' : '';
        var afBadge = af ? '<span class="alba-form-badge alba-form-away">' + esc(af) + '</span>' : '';

        return '<div class="alba-lineup-root">'

             /* ── Header (both views) ── */
             + '<div class="alba-lineup-header-bar">'
             +   '<div class="alba-lh-team alba-lh-home">' + hfBadge + '<span class="alba-lh-name">' + hn + '</span></div>'
             +   '<div class="alba-lh-vs">\u2694\ufe0f</div>'
             +   '<div class="alba-lh-team alba-lh-away"><span class="alba-lh-name">' + an + '</span>' + afBadge + '</div>'
             + '</div>'

             /* ── Landscape pitch (desktop) ── */
             + '<div class="alba-pitch-shell alba-land">'
             +   landSVG
             + '</div>'

             /* ── Portrait pitch (mobile) ── */
             + '<div class="alba-pitch-shell alba-port">'
             +   portSVG
             + '</div>'

             /* ── Coach bar desktop (center below pitch) ── */
             + '<div class="alba-coach-bar-wrap alba-land">' + coachBar + '</div>'

             /* ── Benches (both views) ── */
             + '<div class="alba-benches-row">'
             +   hBench
             +   aBench
             + '</div>'

             + '</div>';
    }


    /* ── Utilities ────────────────────────────────────────── */
    function fadeIn(el) {
        var op = 0;
        var t  = setInterval(function () {
            op = Math.min(op + 0.12, 1);
            el.style.opacity = String(op);
            if (op >= 1) clearInterval(t);
        }, 16);
    }

    function empty(msg) {
        return '<div class="alba-section-empty"><span class="alba-empty-icon">📭</span><span>' + msg + '</span></div>';
    }

    function esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

})();
