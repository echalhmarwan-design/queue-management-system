/* ==========================================================================
   Waiting-room display: polls the last 5 calls every 3 seconds,
   highlights a new call and plays a short chime (after the user enables sound).
   ========================================================================== */
(function () {
    'use strict';

    var API = '../api.php';
    var REFRESH_MS = 3000;
    var SOUND_KEY = 'smartqueue_display_sound';

    var list = document.getElementById('boardList');
    var status = document.getElementById('boardStatus');
    var clock = document.getElementById('clock');
    var soundToggle = document.getElementById('soundToggle');
    var soundLabel = document.getElementById('soundLabel');
    var fullscreenToggle = document.getElementById('fullscreenToggle');

    var lastTopKey = null;
    var lastSignature = null;
    var loading = false;
    var statusTimer = null;
    var newTimer = null;
    var audioContext = null;
    var soundEnabled = false;

    try {
        soundEnabled = window.localStorage.getItem(SOUND_KEY) === 'on';
    } catch (error) {
        soundEnabled = false;
    }

    /* --------------------------------------------------------------------
       Clock
       -------------------------------------------------------------------- */
    function updateClock() {
        var now = new Date();
        clock.textContent = now.toLocaleTimeString('fr-FR', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit'
        });
        clock.dateTime = now.toISOString();
        clock.setAttribute('aria-label', 'Heure actuelle : ' + clock.textContent);
    }

    /* --------------------------------------------------------------------
       Sound (Web Audio, no audio file needed)
       -------------------------------------------------------------------- */
    function ensureAudio() {
        if (!audioContext) {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) { return false; }
            audioContext = new Ctx();
        }
        if (audioContext.state === 'suspended') {
            audioContext.resume().catch(function () { /* ignore */ });
        }
        return true;
    }

    function playChime() {
        if (!soundEnabled || !ensureAudio()) { return; }
        try {
            var now = audioContext.currentTime;
            [880, 1174.66].forEach(function (frequency, index) {
                var oscillator = audioContext.createOscillator();
                var gain = audioContext.createGain();
                var start = now + index * 0.24;
                var stop = start + 0.34;

                oscillator.type = 'sine';
                oscillator.frequency.value = frequency;
                gain.gain.setValueAtTime(0.0001, start);
                gain.gain.exponentialRampToValueAtTime(0.22, start + 0.03);
                gain.gain.exponentialRampToValueAtTime(0.0001, stop);

                oscillator.connect(gain);
                gain.connect(audioContext.destination);
                oscillator.start(start);
                oscillator.stop(stop);
            });
        } catch (error) {
            // Audio is a bonus; never break the display because of it.
        }
    }

    function updateSoundUi() {
        soundToggle.setAttribute('aria-pressed', soundEnabled ? 'true' : 'false');
        soundLabel.textContent = soundEnabled ? 'Son activé' : 'Activer le son';
        soundToggle.classList.toggle('on', soundEnabled);
    }

    soundToggle.addEventListener('click', function () {
        soundEnabled = !soundEnabled;
        try {
            window.localStorage.setItem(SOUND_KEY, soundEnabled ? 'on' : 'off');
        } catch (error) { /* ignore */ }

        if (soundEnabled) {
            ensureAudio();
            playChime();   // confirms the sound works
        }
        updateSoundUi();
    });

    updateSoundUi();

    /* --------------------------------------------------------------------
       Fullscreen
       -------------------------------------------------------------------- */
    if (!document.fullscreenEnabled) {
        fullscreenToggle.hidden = true;
    }

    fullscreenToggle.addEventListener('click', function () {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen().catch(function () { /* ignore */ });
        } else {
            document.exitFullscreen().catch(function () { /* ignore */ });
        }
    });

    /* --------------------------------------------------------------------
       Board rendering
       -------------------------------------------------------------------- */
    function showStatus(text, type, timeout) {
        window.clearTimeout(statusTimer);
        status.textContent = text;
        status.className = 'board-status ' + (type || 'info');
        status.hidden = false;
        if (timeout) {
            statusTimer = window.setTimeout(function () {
                status.hidden = true;
            }, timeout);
        }
    }

    function hideStatus() {
        window.clearTimeout(statusTimer);
        status.hidden = true;
    }

    function createCard(item, isNew) {
        var li = document.createElement('li');
        li.className = 'call-card' + (isNew ? ' is-new' : '');

        var ticket = document.createElement('span');
        ticket.className = 'call-ticket';
        ticket.textContent = item.ticket_number;

        var details = document.createElement('span');
        details.className = 'call-details';

        var counterLabel = document.createElement('span');
        counterLabel.className = 'call-label';
        counterLabel.textContent = 'Guichet';

        var counter = document.createElement('span');
        counter.className = 'call-counter';
        counter.textContent = item.counter_name || '—';

        var service = document.createElement('span');
        service.className = 'call-service';
        service.textContent = item.service_name || '';

        details.appendChild(counterLabel);
        details.appendChild(counter);
        details.appendChild(service);

        var right = document.createElement('span');
        right.className = 'call-right';

        var state = document.createElement('span');
        state.className = 'call-state state-' + item.status;
        state.textContent = item.status === 'called' ? 'Appelé'
            : (item.status === 'served' ? 'Servi' : 'Absent');

        var time = document.createElement('time');
        time.className = 'call-time';
        time.textContent = item.called_time || '';
        if (item.called_at) {
            time.dateTime = item.called_at.replace(' ', 'T');
        }

        if (isNew) {
            var badge = document.createElement('span');
            badge.className = 'new-badge';
            badge.textContent = 'Nouvel appel';
            right.appendChild(badge);
        }

        right.appendChild(state);
        right.appendChild(time);

        li.appendChild(ticket);
        li.appendChild(details);
        li.appendChild(right);
        return li;
    }

    function renderBoard(items) {
        var topKey = items.length
            ? items[0].ticket_id + '@' + items[0].called_at
            : '';
        var signature = items.map(function (item) {
            return item.ticket_id + '@' + item.called_at + '#' + item.status;
        }).join('|');

        var isNewCall = lastTopKey !== null && topKey !== '' && topKey !== lastTopKey;

        // Avoid rebuilding identical content (keeps the page calm and fast).
        if (signature === lastSignature && items.length > 0) {
            lastTopKey = topKey;
            return;
        }

        lastSignature = signature;
        lastTopKey = topKey;

        list.replaceChildren();

        if (!items.length) {
            var empty = document.createElement('li');
            empty.className = 'call-card empty';
            empty.textContent = 'Aucun ticket appelé pour le moment.';
            list.appendChild(empty);
            return;
        }

        var fragment = document.createDocumentFragment();
        items.forEach(function (item, index) {
            fragment.appendChild(createCard(item, index === 0 && isNewCall));
        });
        list.appendChild(fragment);

        if (isNewCall) {
            var top = items[0];
            playChime();
            showStatus(
                'Nouvel appel : ' + top.ticket_number + ' au ' + (top.counter_name || 'guichet'),
                'new',
                12000
            );

            // Remove the highlight after a while, but keep the item in place.
            window.clearTimeout(newTimer);
            newTimer = window.setTimeout(function () {
                var first = list.querySelector('.call-card.is-new');
                if (first) { first.classList.remove('is-new'); }
            }, 12000);
        }
    }

    /* --------------------------------------------------------------------
       Polling
       -------------------------------------------------------------------- */
    function fetchBoard() {
        if (loading) { return; }
        loading = true;

        fetch(API + '?action=board&_=' + Date.now(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return { ok: false };
                }).then(function (body) {
                    return { ok: response.ok, body: body };
                });
            })
            .then(function (result) {
                if (!result.ok || !result.body.ok) {
                    throw new Error('board unavailable');
                }
                document.body.classList.remove('offline');
                if (status.classList.contains('offline')) {
                    hideStatus();
                }
                renderBoard(Array.isArray(result.body.items) ? result.body.items : []);
            })
            .catch(function () {
                document.body.classList.add('offline');
                showStatus('Connexion perdue. Nouvelle tentative…', 'offline', 0);
            })
            .finally(function () {
                loading = false;
            });
    }

    updateClock();
    window.setInterval(updateClock, 1000);
    fetchBoard();
    window.setInterval(fetchBoard, REFRESH_MS);

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { fetchBoard(); }
    });
}());
