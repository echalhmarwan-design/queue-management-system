/* Agent desk: live polling + ticket actions (vanilla JS, no dependencies). */
(function () {
    'use strict';

    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = csrfMeta ? csrfMeta.content : '';
    var endpoint = 'index.php';
    var pollTimer = null;
    var pollInterval = 4000;
    var busy = false;

    var els = {
        subtitle: document.getElementById('deskSubtitle'),
        chip: document.getElementById('counterChip'),
        dot: document.getElementById('counterDot'),
        counterStatus: document.getElementById('counterStatusText'),
        toggleCounter: document.getElementById('toggleCounterBtn'),
        noCounter: document.getElementById('noCounterPanel'),
        panel: document.getElementById('deskPanel'),
        message: document.getElementById('globalMessage'),
        statCurrent: document.getElementById('statCurrent'),
        statWaiting: document.getElementById('statWaiting'),
        statServed: document.getElementById('statServed'),
        statAbsent: document.getElementById('statAbsent'),
        noCurrent: document.getElementById('noCurrent'),
        current: document.getElementById('currentTicket'),
        currentNumber: document.getElementById('currentNumber'),
        currentTime: document.getElementById('currentTime'),
        currentWait: document.getElementById('currentWait'),
        callNext: document.getElementById('callNextBtn'),
        callHint: document.getElementById('callHint'),
        waitingBody: document.getElementById('waitingBody'),
        waitingPill: document.getElementById('waitingPill')
    };

    var messageTimer = null;

    function showMessage(text, type) {
        if (!els.message) { return; }
        els.message.textContent = text;
        els.message.className = 'alert alert-' + (type || 'info');
        els.message.hidden = false;
        window.clearTimeout(messageTimer);
        messageTimer = window.setTimeout(function () {
            els.message.hidden = true;
        }, 4500);
    }

    function setBusy(value) {
        busy = value;
        document.body.classList.toggle('is-busy', value);
    }

    function setText(el, text) {
        if (el) { el.textContent = String(text); }
    }

    function renderState(state) {
        if (!state) { return; }

        if (!state.counter) {
            els.noCounter.hidden = false;
            els.panel.hidden = true;
            els.chip.hidden = true;
            setText(els.subtitle, 'No counter assigned to this account.');
            return;
        }

        els.noCounter.hidden = true;
        els.panel.hidden = false;
        els.chip.hidden = false;

        var counter = state.counter;
        var isOpen = counter.status === 'open';
        var serviceName = counter.service_name || 'No service assigned';
        setText(els.subtitle, counter.name + ' · ' + serviceName + ' · today');
        setText(els.counterStatus, isOpen ? 'Open' : 'Closed');
        els.dot.classList.toggle('open', isOpen);
        els.toggleCounter.textContent = isOpen ? 'Close counter' : 'Open counter';
        els.toggleCounter.setAttribute('aria-pressed', isOpen ? 'true' : 'false');

        setText(els.statWaiting, state.waiting_count);
        setText(els.statServed, state.served_today);
        setText(els.statAbsent, state.absent_today);
        setText(els.waitingPill, state.waiting_count);
        setText(els.statCurrent, state.current ? state.current.ticket_number : '—');

        // --- Current ticket ------------------------------------------------
        if (state.current) {
            els.noCurrent.hidden = true;
            els.current.hidden = false;
            setText(els.currentNumber, state.current.ticket_number);
            setText(els.currentTime, state.current.called_time);
            setText(els.currentWait, state.current.minutes_since_call);
        } else {
            els.noCurrent.hidden = false;
            els.current.hidden = true;
        }

        // --- Call next button ---------------------------------------------
        var canCall = isOpen && !state.current && counter.service_id !== null;
        els.callNext.disabled = !canCall;
        if (!isOpen) {
            els.callHint.textContent = 'Open the counter to call tickets.';
        } else if (counter.service_id === null) {
            els.callHint.textContent = 'No service is assigned to this counter. Ask an administrator.';
        } else if (state.current) {
            els.callHint.textContent = 'Finish or recall the current ticket before calling the next one.';
        } else if (state.waiting_count === 0) {
            els.callHint.textContent = 'No customers are waiting right now.';
        } else {
            els.callHint.textContent = 'Ready to call the next customer.';
        }

        // --- Waiting list ---------------------------------------------------
        if (!state.waiting.length) {
            els.waitingBody.innerHTML = '';
            var emptyRow = document.createElement('tr');
            var emptyCell = document.createElement('td');
            emptyCell.colSpan = 4;
            emptyCell.className = 'muted';
            emptyCell.textContent = 'Nobody is waiting.';
            emptyRow.appendChild(emptyCell);
            els.waitingBody.appendChild(emptyRow);
        } else {
            var fragment = document.createDocumentFragment();
            state.waiting.forEach(function (ticket, index) {
                var tr = document.createElement('tr');
                if (index === 0) { tr.className = 'next-row'; }

                var pos = document.createElement('td');
                pos.textContent = index + 1;

                var num = document.createElement('td');
                num.className = 'ticket-cell';
                num.textContent = ticket.ticket_number;

                var taken = document.createElement('td');
                taken.textContent = ticket.created_time;

                var wait = document.createElement('td');
                wait.textContent = ticket.wait_minutes + ' min';

                tr.appendChild(pos);
                tr.appendChild(num);
                tr.appendChild(taken);
                tr.appendChild(wait);
                fragment.appendChild(tr);
            });
            els.waitingBody.replaceChildren(fragment);
        }
    }

    function fetchState() {
        if (busy) { return Promise.resolve(); }
        return fetch(endpoint + '?ajax=state&_=' + Date.now(), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        })
            .then(function (response) {
                return response.json().then(function (body) {
                    return { status: response.status, body: body };
                });
            })
            .then(function (result) {
                if (result.status === 200 && result.body.ok) {
                    renderState(result.body.state);
                    document.body.classList.remove('offline');
                } else if (result.status === 401 || result.status === 403) {
                    window.location.href = '../login.html';
                } else {
                    throw new Error(result.body.error || 'Could not refresh the queue.');
                }
            })
            .catch(function () {
                // Keep the last known state; show a subtle offline indicator.
                document.body.classList.add('offline');
            });
    }

    function action(name, extra) {
        if (busy) { return; }
        setBusy(true);

        var data = new FormData();
        data.append('action', name);
        data.append('csrf_token', csrfToken);
        if (extra) {
            Object.keys(extra).forEach(function (key) {
                data.append(key, extra[key]);
            });
        }

        fetch(endpoint, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            cache: 'no-store'
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return { ok: false, error: 'Unexpected server response.' };
                }).then(function (body) {
                    return { status: response.status, body: body };
                });
            })
            .then(function (result) {
                if (result.body.ok) {
                    if (result.body.state) {
                        renderState(result.body.state);
                    }
                    if (result.body.message) {
                        showMessage(result.body.message, result.body.called === false ? 'info' : 'success');
                    }
                } else {
                    showMessage(result.body.error || 'The action failed.', 'error');
                    if (result.status === 419 || (result.status === 403 && result.body.code === 'csrf')) {
                        // Session expired: reload to get a fresh token.
                        window.setTimeout(function () { window.location.reload(); }, 1500);
                    }
                }
            })
            .catch(function () {
                showMessage('Network error. Check the connection to the server.', 'error');
            })
            .finally(function () {
                setBusy(false);
                fetchState();
            });
    }

    els.callNext.addEventListener('click', function () {
        action('call_next');
    });

    els.toggleCounter.addEventListener('click', function () {
        action('toggle_counter');
    });

    document.querySelectorAll('[data-action]').forEach(function (button) {
        button.addEventListener('click', function () {
            var name = button.getAttribute('data-action');
            var currentNumber = els.currentNumber.textContent;
            var stateData = window.__agentState;
            var ticketId = stateData && stateData.current ? stateData.current.id : null;
            if (!ticketId) {
                showMessage('There is no current ticket.', 'error');
                return;
            }

            var payload = { ticket_id: ticketId };
            if (name === 'finish') {
                var status = button.getAttribute('data-status');
                if (status === 'absent' && !window.confirm('Mark ticket ' + currentNumber + ' as absent?')) {
                    return;
                }
                payload.status = status;
            }
            action(name, payload);
        });
    });

    // Keep the latest state for button handlers (avoids hidden DOM parsing).
    var originalRender = renderState;
    renderState = function (state) {
        window.__agentState = state;
        originalRender(state);
    };

    function startPolling() {
        fetchState();
        if (pollTimer) { window.clearInterval(pollTimer); }
        pollTimer = window.setInterval(function () {
            if (!document.hidden) { fetchState(); }
        }, pollInterval);
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { fetchState(); }
    });

    startPolling();
}());
