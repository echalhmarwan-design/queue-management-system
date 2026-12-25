/* ==========================================================================
   Visitor page (French / English / Arabic + RTL)
   - takes its data from ../api.php
   - keeps the ticket in localStorage so a refresh does not lose it
   - polls the ticket status and the service waiting counts
   ========================================================================== */
(function () {
    'use strict';

    var API = '../api.php';
    var TICKET_KEY = 'smartqueue_ticket_v1';
    var LANG_KEY = 'smartqueue_lang';
    var POLL_TICKET_MS = 5000;
    var POLL_SERVICES_MS = 15000;

    /* --------------------------------------------------------------------
       Translations. Missing keys fall back to French.
       -------------------------------------------------------------------- */
    var I18N = {
        fr: {
            pageTitle: "Smart Queue — Gestion des files d'attente",
            skipLink: 'Aller au contenu',
            languageLabel: 'Changer de langue',
            heroTitle: "Bienvenue dans notre système de gestion des files d'attente",
            heroSubtitle: 'Choisissez un service, prenez un ticket et suivez votre position en temps réel.',
            chooseService: 'Choisissez votre service',
            chooseServiceHelp: 'Touchez une carte pour la sélectionner.',
            refresh: 'Actualiser',
            loading: 'Chargement des services…',
            noServices: "Aucun service n'est disponible pour le moment. Merci de patienter.",
            takeTicket: 'Obtenir un ticket',
            selectHint: "Sélectionnez d'abord un service.",
            activeTicketHint: "Vous avez déjà un ticket. Vous pourrez en prendre un autre lorsqu'il sera terminé.",
            noCounterTake: "Aucun guichet n'est ouvert pour ce service. Le ticket ne peut pas être pris pour le moment.",
            serviceUnavailable: "Ce service n'est plus disponible.",
            selectedHint: '{name} sélectionné',
            yourTicket: 'Votre ticket',
            statusLabel: 'Statut',
            positionLabel: 'Position',
            estimatedLabel: 'Attente estimée',
            counterLabel: 'Guichet',
            printTicket: 'Imprimer le ticket',
            cancelTicket: 'Annuler le ticket',
            newTicket: 'Prendre un nouveau ticket',
            queueInfo: 'Informations sur la file',
            waitingNow: 'Personnes en attente',
            openCountersLabel: 'Guichets ouverts',
            liveHint: 'Les informations se mettent à jour automatiquement toutes les quelques secondes.',
            footerText: 'Tous droits réservés',
            waitingMeta: '{count} en attente',
            countersMeta: '{count} guichet(s) ouvert(s)',
            noOpenCounterShort: 'Aucun guichet ouvert',
            status_waiting: 'En attente',
            status_called: 'Appelé',
            status_served: 'Servi',
            status_absent: 'Absent',
            status_cancelled: 'Annulé',
            positionCalled: 'À vous !',
            peopleAhead: '{count} personne(s) devant vous',
            nextUp: 'Vous êtes le prochain !',
            estimateMinutes: '{count} min',
            lessThanMinute: "Moins d'une minute",
            nowServing: 'Maintenant',
            calledNotice: "C'est votre tour ! Présentez-vous au guichet {counter}.",
            calledNoticeNoCounter: "C'est votre tour ! Présentez-vous au guichet.",
            waitingNoCounterNotice: "Aucun guichet n'est ouvert pour ce service. Votre ticket reste valable : il sera appelé dès qu'un guichet ouvrira.",
            finishedNotice: 'Ce ticket est terminé ({status}).',
            ticketCreated: 'Ticket pris à {time}',
            ticketTaken: 'Votre ticket {number} a été créé.',
            cancelConfirm: 'Voulez-vous vraiment annuler le ticket {number} ?',
            cancelSuccess: 'Votre ticket a été annulé.',
            notFound: "Ce ticket n'existe plus (les tickets sont valables pour la journée).",
            networkError: 'Connexion impossible. Vérifiez le réseau et réessayez.',
            rateLimited: 'Trop de demandes. Patientez quelques minutes avant de réessayer.',
            existingTicket: 'Vous avez déjà un ticket actif.',
            takeError: "Le ticket n'a pas pu être créé. Réessayez.",
            cancelError: "Le ticket n'a pas pu être annulé. Réessayez.",
            loadError: 'Impossible de charger les services.',
            unknownError: 'Une erreur est survenue. Réessayez.'
        },
        en: {
            pageTitle: 'Smart Queue — Queue management',
            skipLink: 'Skip to content',
            languageLabel: 'Change language',
            heroTitle: 'Welcome to our queue management system',
            heroSubtitle: 'Choose a service, take a ticket and follow your position in real time.',
            chooseService: 'Choose your service',
            chooseServiceHelp: 'Tap a card to select it.',
            refresh: 'Refresh',
            loading: 'Loading services…',
            noServices: 'No service is available right now. Please wait.',
            takeTicket: 'Get a ticket',
            selectHint: 'Please select a service first.',
            activeTicketHint: 'You already have a ticket. You can take another one when it is finished.',
            noCounterTake: 'No counter is open for this service, so a ticket cannot be taken right now.',
            serviceUnavailable: 'This service is no longer available.',
            selectedHint: '{name} selected',
            yourTicket: 'Your ticket',
            statusLabel: 'Status',
            positionLabel: 'Position',
            estimatedLabel: 'Estimated wait',
            counterLabel: 'Counter',
            printTicket: 'Print ticket',
            cancelTicket: 'Cancel ticket',
            newTicket: 'Take a new ticket',
            queueInfo: 'Queue information',
            waitingNow: 'People waiting',
            openCountersLabel: 'Open counters',
            liveHint: 'Information refreshes automatically every few seconds.',
            footerText: 'All rights reserved',
            waitingMeta: '{count} waiting',
            countersMeta: '{count} counter(s) open',
            noOpenCounterShort: 'No counter open',
            status_waiting: 'Waiting',
            status_called: 'Called',
            status_served: 'Served',
            status_absent: 'Absent',
            status_cancelled: 'Cancelled',
            positionCalled: 'Your turn!',
            peopleAhead: '{count} person(s) ahead of you',
            nextUp: 'You are next!',
            estimateMinutes: '{count} min',
            lessThanMinute: 'Less than a minute',
            nowServing: 'Now',
            calledNotice: 'It is your turn! Please go to {counter}.',
            calledNoticeNoCounter: 'It is your turn! Please go to the counter.',
            waitingNoCounterNotice: 'No counter is open for this service. Your ticket is still valid and will be called when a counter opens.',
            finishedNotice: 'This ticket is finished ({status}).',
            ticketCreated: 'Ticket taken at {time}',
            ticketTaken: 'Your ticket {number} has been created.',
            cancelConfirm: 'Are you sure you want to cancel ticket {number}?',
            cancelSuccess: 'Your ticket has been cancelled.',
            notFound: 'This ticket no longer exists (tickets are valid for one day).',
            networkError: 'Cannot reach the server. Check the network and try again.',
            rateLimited: 'Too many requests. Please wait a few minutes.',
            existingTicket: 'You already have an active ticket.',
            takeError: 'The ticket could not be created. Please try again.',
            cancelError: 'The ticket could not be cancelled. Please try again.',
            loadError: 'Could not load the services.',
            unknownError: 'Something went wrong. Please try again.'
        },
        ar: {
            pageTitle: 'سمارت كيو — إدارة الانتظار',
            skipLink: 'تخطَّ إلى المحتوى',
            languageLabel: 'تغيير اللغة',
            heroTitle: 'مرحبًا بكم في نظام إدارة الانتظار',
            heroSubtitle: 'اختر خدمة، احصل على تذكرة وتابع موقعك في الوقت الفعلي.',
            chooseService: 'اختر الخدمة',
            chooseServiceHelp: 'اضغط على بطاقة لاختيارها.',
            refresh: 'تحديث',
            loading: 'جارٍ تحميل الخدمات…',
            noServices: 'لا توجد خدمة متاحة حاليًا. يرجى الانتظار.',
            takeTicket: 'احصل على تذكرة',
            selectHint: 'اختر خدمة أولًا.',
            activeTicketHint: 'لديك تذكرة بالفعل. يمكنك الحصول على أخرى بعد انتهائها.',
            noCounterTake: 'لا يوجد شباك مفتوح لهذه الخدمة. لا يمكن الحصول على تذكرة الآن.',
            serviceUnavailable: 'هذه الخدمة لم تعد متاحة.',
            selectedHint: 'تم اختيار {name}',
            yourTicket: 'تذكرتك',
            statusLabel: 'الحالة',
            positionLabel: 'الموقع',
            estimatedLabel: 'الانتظار المتوقع',
            counterLabel: 'الشباك',
            printTicket: 'طباعة التذكرة',
            cancelTicket: 'إلغاء التذكرة',
            newTicket: 'الحصول على تذكرة جديدة',
            queueInfo: 'معلومات الطابور',
            waitingNow: 'الأشخاص في الانتظار',
            openCountersLabel: 'الشبابيك المفتوحة',
            liveHint: 'تتحدّث المعلومات تلقائيًا كل بضع ثوانٍ.',
            footerText: 'جميع الحقوق محفوظة',
            waitingMeta: '{count} في الانتظار',
            countersMeta: '{count} شباك مفتوح',
            noOpenCounterShort: 'لا يوجد شباك مفتوح',
            status_waiting: 'في الانتظار',
            status_called: 'تم النداء',
            status_served: 'تمت الخدمة',
            status_absent: 'غائب',
            status_cancelled: 'ملغاة',
            positionCalled: 'دورك!',
            peopleAhead: 'أمامك {count} شخص',
            nextUp: 'أنت التالي!',
            estimateMinutes: '{count} دقيقة',
            lessThanMinute: 'أقل من دقيقة',
            nowServing: 'الآن',
            calledNotice: 'حان دورك! توجّه إلى {counter}.',
            calledNoticeNoCounter: 'حان دورك! توجّه إلى الشباك.',
            waitingNoCounterNotice: 'لا يوجد شباك مفتوح لهذه الخدمة. تذكرتك صالحة وسيتم النداء عليها عند فتح شباك.',
            finishedNotice: 'انتهت هذه التذكرة ({status}).',
            ticketCreated: 'تم أخذ التذكرة في {time}',
            ticketTaken: 'تم إنشاء تذكرتك {number}.',
            cancelConfirm: 'هل تريد إلغاء التذكرة {number}؟',
            cancelSuccess: 'تم إلغاء تذكرتك.',
            notFound: 'هذه التذكرة لم تعد موجودة (التذاكر صالحة ليوم واحد).',
            networkError: 'تعذّر الاتصال بالخادم. تحقّق من الشبكة وحاول مجددًا.',
            rateLimited: 'طلبات كثيرة جدًا. يرجى الانتظار بضع دقائق.',
            existingTicket: 'لديك تذكرة نشطة بالفعل.',
            takeError: 'تعذّر إنشاء التذكرة. حاول مجددًا.',
            cancelError: 'تعذّر إلغاء التذكرة. حاول مجددًا.',
            loadError: 'تعذّر تحميل الخدمات.',
            unknownError: 'حدث خطأ. حاول مجددًا.'
        }
    };

    var lang = 'fr';
    var services = [];
    var selectedServiceId = null;
    var ticket = null;            // latest ticket payload + token
    var csrfToken = '';
    var ticketTimer = null;
    var servicesTimer = null;
    var messageTimer = null;
    var takingTicket = false;
    var cancelling = false;

    var els = {};
    var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* --------------------------------------------------------------------
       Small helpers
       -------------------------------------------------------------------- */
    function t(key, vars) {
        var bundle = I18N[lang] || I18N.fr;
        var text = bundle[key] !== undefined ? bundle[key] : (I18N.fr[key] !== undefined ? I18N.fr[key] : key);
        if (vars) {
            Object.keys(vars).forEach(function (name) {
                text = text.replace(new RegExp('\\{' + name + '\\}', 'g'), String(vars[name]));
            });
        }
        return text;
    }

    function ApiError(message, status, code, data) {
        this.name = 'ApiError';
        this.message = message;
        this.status = status;
        this.code = code;
        this.data = data;
    }
    ApiError.prototype = Object.create(Error.prototype);

    function showMessage(text, type, duration) {
        if (!els.message) { return; }
        els.message.textContent = text;
        els.message.className = 'alert alert-' + (type || 'info');
        els.message.hidden = false;
        window.clearTimeout(messageTimer);
        messageTimer = window.setTimeout(function () {
            els.message.hidden = true;
        }, duration || 7000);
    }

    function hideMessage() {
        if (els.message) { els.message.hidden = true; }
    }

    function scrollToTicket() {
        if (!els.ticketPanel) { return; }
        els.ticketPanel.scrollIntoView({
            behavior: reduceMotion ? 'auto' : 'smooth',
            block: 'start'
        });
    }

    function scrollToServices() {
        if (els.servicesList) {
            els.servicesList.scrollIntoView({
                behavior: reduceMotion ? 'auto' : 'smooth',
                block: 'start'
            });
        }
    }

    function readStoredTicket() {
        try {
            var raw = window.localStorage.getItem(TICKET_KEY);
            if (!raw) { return null; }
            var parsed = JSON.parse(raw);
            if (!parsed || !parsed.id || !parsed.token) { return null; }
            return { id: Number(parsed.id), token: String(parsed.token) };
        } catch (error) {
            return null;
        }
    }

    function storeTicket(id, token) {
        try {
            window.localStorage.setItem(TICKET_KEY, JSON.stringify({ id: id, token: token }));
        } catch (error) {
            // Private browsing may block localStorage; the page still works
            // until refresh. The API session also remembers the ticket.
        }
    }

    function clearStoredTicket() {
        try {
            window.localStorage.removeItem(TICKET_KEY);
        } catch (error) { /* ignore */ }
    }

    function getLanguage() {
        // The visitor page is French by default; a previous choice is remembered.
        var saved = null;
        try { saved = window.localStorage.getItem(LANG_KEY); } catch (error) { /* ignore */ }
        return saved && I18N[saved] ? saved : 'fr';
    }

    function saveLanguage(value) {
        try { window.localStorage.setItem(LANG_KEY, value); } catch (error) { /* ignore */ }
    }

    /* --------------------------------------------------------------------
       HTTP
       -------------------------------------------------------------------- */
    function apiUrl(action, params) {
        var url = new URL(API, window.location.href);
        url.searchParams.set('action', action);
        if (params) {
            Object.keys(params).forEach(function (key) {
                url.searchParams.set(key, params[key]);
            });
        }
        url.searchParams.set('_', Date.now());
        return url.toString();
    }

    function parseResponse(response) {
        return response.json().catch(function () {
            return { ok: false, error: 'Unexpected server response.', code: 'bad_response' };
        }).then(function (body) {
            return { response: response, body: body };
        });
    }

    async function apiGet(action, params) {
        var response;
        try {
            response = await fetch(apiUrl(action, params), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                cache: 'no-store'
            });
        } catch (error) {
            throw new ApiError(t('networkError'), 0, 'network', null);
        }

        var result = await parseResponse(response);
        if (!response.ok || result.body.ok === false) {
            throw new ApiError(
                result.body.error || t('unknownError'),
                response.status,
                result.body.code,
                result.body
            );
        }
        return result.body;
    }

    async function fetchCsrf() {
        try {
            var data = await apiGet('token');
            csrfToken = data.csrf_token || '';
        } catch (error) {
            csrfToken = '';
        }
    }

    async function apiPost(action, fields, retried) {
        if (!csrfToken) {
            await fetchCsrf();
        }

        var form = new FormData();
        form.append('action', action);
        form.append('csrf_token', csrfToken);
        Object.keys(fields || {}).forEach(function (key) {
            form.append(key, fields[key]);
        });

        var response;
        try {
            response = await fetch(apiUrl(action), {
                method: 'POST',
                body: form,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                cache: 'no-store'
            });
        } catch (error) {
            throw new ApiError(t('networkError'), 0, 'network', null);
        }

        var result = await parseResponse(response);

        // Session expired: get a new token and retry once.
        if ((response.status === 419 || response.status === 403) && !retried) {
            await fetchCsrf();
            return apiPost(action, fields, true);
        }

        if (!response.ok || result.body.ok === false) {
            throw new ApiError(
                result.body.error || t('unknownError'),
                response.status,
                result.body.code,
                result.body
            );
        }
        return result.body;
    }

    /* --------------------------------------------------------------------
       Language / static labels
       -------------------------------------------------------------------- */
    function applyStaticTranslations() {
        document.documentElement.lang = lang;
        document.documentElement.dir = lang === 'ar' ? 'rtl' : 'ltr';
        document.title = t('pageTitle');

        document.querySelectorAll('[data-i18n]').forEach(function (element) {
            element.textContent = t(element.getAttribute('data-i18n'));
        });
        document.querySelectorAll('[data-i18n-aria-label]').forEach(function (element) {
            element.setAttribute('aria-label', t(element.getAttribute('data-i18n-aria-label')));
        });
        document.querySelectorAll('.lang-switch button').forEach(function (button) {
            button.setAttribute('aria-pressed', button.dataset.lang === lang ? 'true' : 'false');
        });
    }

    function setLanguage(value) {
        if (!I18N[value]) { return; }
        lang = value;
        saveLanguage(value);
        hideMessage();
        applyStaticTranslations();
        renderServices();
        renderTicket();
        updateInfo();
        updateSelectionUi();
    }

    /* --------------------------------------------------------------------
       Services
       -------------------------------------------------------------------- */
    function renderServices() {
        if (!els.servicesList) { return; }

        els.servicesLoading.hidden = true;
        els.servicesList.replaceChildren();

        if (!services.length) {
            els.noServices.hidden = false;
            updateInfo();
            updateSelectionUi();
            return;
        }

        els.noServices.hidden = true;
        var fragment = document.createDocumentFragment();

        services.forEach(function (service) {
            var item = document.createElement('div');
            item.className = 'service-item';
            item.setAttribute('role', 'listitem');

            var card = document.createElement('button');
            card.type = 'button';
            card.className = 'service-card';
            card.dataset.id = String(service.id);
            card.setAttribute('aria-pressed', selectedServiceId === service.id ? 'true' : 'false');

            if (service.open_counters === 0) {
                card.classList.add('no-counter');
            }
            if (selectedServiceId === service.id) {
                card.classList.add('selected');
            }

            var prefix = document.createElement('span');
            prefix.className = 'service-prefix';
            prefix.setAttribute('aria-hidden', 'true');
            prefix.textContent = service.prefix;

            var body = document.createElement('span');
            body.className = 'service-body';

            var name = document.createElement('span');
            name.className = 'service-name';
            name.textContent = service.name;

            var meta = document.createElement('span');
            meta.className = 'service-meta';
            meta.textContent = t('waitingMeta', { count: service.waiting }) + ' · '
                + t('countersMeta', { count: service.open_counters });

            body.appendChild(name);
            body.appendChild(meta);

            if (service.open_counters === 0) {
                var warning = document.createElement('span');
                warning.className = 'service-warning';
                warning.textContent = t('noOpenCounterShort');
                body.appendChild(warning);
            }

            var check = document.createElement('span');
            check.className = 'service-check';
            check.setAttribute('aria-hidden', 'true');
            check.textContent = '✓';

            card.appendChild(prefix);
            card.appendChild(body);
            card.appendChild(check);
            item.appendChild(card);

            card.addEventListener('click', function () {
                selectService(service.id);
            });

            fragment.appendChild(item);
        });

        els.servicesList.appendChild(fragment);
        updateInfo();
        updateSelectionUi();
    }

    function selectService(id) {
        selectedServiceId = id;
        document.querySelectorAll('.service-card').forEach(function (card) {
            var isSelected = Number(card.dataset.id) === id;
            card.classList.toggle('selected', isSelected);
            card.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        });
        updateInfo();
        updateSelectionUi();
    }

    function selectedService() {
        if (selectedServiceId === null) { return null; }
        return services.find(function (service) {
            return service.id === selectedServiceId;
        }) || null;
    }

    function ticketIsActive() {
        return ticket !== null && (ticket.status === 'waiting' || ticket.status === 'called');
    }

    function updateSelectionUi() {
        if (!els.selectionHint) { return; }

        var service = selectedService();
        var disabled = true;
        var hint = t('selectHint');

        if (ticketIsActive()) {
            hint = t('activeTicketHint');
        } else if (!service) {
            hint = t('selectHint');
        } else if (service.open_counters === 0) {
            hint = t('noCounterTake');
        } else {
            hint = t('selectedHint', { name: service.name });
            disabled = false;
        }

        els.selectionHint.textContent = hint;
        els.ticketButton.disabled = disabled || takingTicket;
        els.ticketButton.classList.toggle('loading', takingTicket);
    }

    function loadServices(silent) {
        return apiGet('services')
            .then(function (data) {
                services = Array.isArray(data.services) ? data.services : [];
                if (selectedServiceId !== null && !selectedService()) {
                    selectedServiceId = null;
                }
                renderServices();
            })
            .catch(function (error) {
                els.servicesLoading.hidden = true;
                if (!silent) {
                    showMessage(error.status === 0 ? t('networkError') : t('loadError'), 'error');
                }
            });
    }

    /* --------------------------------------------------------------------
       Ticket display
       -------------------------------------------------------------------- */
    function statusLabel(status) {
        return t('status_' + status);
    }

    function estimateText(currentTicket) {
        if (currentTicket.status === 'called') { return t('nowServing'); }
        if (currentTicket.status !== 'waiting') { return '—'; }
        var minutes = Number(currentTicket.estimated_minutes || 0);
        if (minutes <= 0) { return t('lessThanMinute'); }
        return t('estimateMinutes', { count: minutes });
    }

    function positionText(currentTicket) {
        if (currentTicket.status === 'called') { return t('positionCalled'); }
        if (currentTicket.status !== 'waiting') { return '—'; }
        return String(currentTicket.position || '—');
    }

    function renderTicket(options) {
        if (!els.ticketPanel) { return; }

        if (!ticket) {
            els.ticketPanel.hidden = true;
            els.ticketPanel.removeAttribute('data-status');
            return;
        }

        var previousStatus = els.ticketPanel.dataset.status;
        els.ticketPanel.hidden = false;
        els.ticketPanel.dataset.status = ticket.status;

        els.ticketNumber.textContent = ticket.ticket_number;
        els.ticketService.textContent = ticket.service ? ticket.service.name : '—';
        els.ticketStatusValue.textContent = statusLabel(ticket.status);
        els.ticketStatusValue.className = 'status-pill status-' + ticket.status;
        els.ticketPosition.textContent = positionText(ticket);
        els.ticketEstimate.textContent = estimateText(ticket);
        els.ticketCounter.textContent = ticket.status === 'called'
            ? (ticket.counter_name || '—')
            : '—';
        els.ticketTime.textContent = t('ticketCreated', { time: ticket.created_time || '—' });

        // Contextual notice.
        var notice = '';
        var isWarning = false;
        if (ticket.status === 'waiting') {
            if (ticket.open_counters === 0) {
                notice = t('waitingNoCounterNotice');
                isWarning = true;
            } else if (ticket.people_ahead === 0) {
                notice = t('nextUp');
            } else {
                notice = t('peopleAhead', { count: ticket.people_ahead });
            }
        } else if (ticket.status === 'called') {
            notice = ticket.counter_name
                ? t('calledNotice', { counter: ticket.counter_name })
                : t('calledNoticeNoCounter');
        } else {
            notice = t('finishedNotice', { status: statusLabel(ticket.status) });
        }

        els.ticketNotice.textContent = notice;
        els.ticketNotice.hidden = notice === '';
        els.ticketNotice.classList.toggle('warning', isWarning);

        var active = ticketIsActive();
        els.cancelButton.hidden = !active;
        els.newTicketButton.hidden = active;
        els.printButton.hidden = false;

        // Highlight a fresh call.
        if (previousStatus !== ticket.status && ticket.status === 'called' && previousStatus !== '') {
            els.ticketPanel.classList.remove('just-called');
            // Force the CSS animation to restart.
            void els.ticketPanel.offsetWidth;
            els.ticketPanel.classList.add('just-called');
            window.setTimeout(function () {
                els.ticketPanel.classList.remove('just-called');
            }, 2500);
        }

        if (options && options.scroll) {
            scrollToTicket();
        }
    }

    function adoptTicket(payload, token, options) {
        if (!payload || !token) { return; }
        ticket = Object.assign({}, payload, { token: token });
        storeTicket(payload.id, token);
        renderTicket(options);
        updateInfo();
        updateSelectionUi();
    }

    function refreshTicket(options) {
        var stored = readStoredTicket();
        if (!stored) {
            return Promise.resolve();
        }
        // Do not poll a ticket that is already finished.
        if (ticket && !ticketIsActive() && !options?.force) {
            return Promise.resolve();
        }

        return apiGet('ticket', { id: stored.id, token: stored.token })
            .then(function (data) {
                var oldStatus = ticket ? ticket.status : null;
                ticket = Object.assign({}, data.ticket, { token: stored.token });
                renderTicket(options);

                if (oldStatus && oldStatus !== ticket.status && ticket.status === 'called') {
                   if (navigator.vibrate) { navigator.vibrate([200, 100, 200]); }
                    showMessage(
                        ticket.counter_name
                            ? t('calledNotice', { counter: ticket.counter_name })
                            : t('calledNoticeNoCounter'),
                        'success',
                        12000
                    );
                }

                updateInfo();
                updateSelectionUi();
            })
            .catch(function (error) {
                if (error.status === 404
                    || (error.status === 400 && (error.code === 'invalid_token' || error.code === 'invalid_id'))) {
                    // The ticket is from a previous day or the stored token is corrupt.
                    clearStoredTicket();
                    ticket = null;
                    renderTicket();
                    updateInfo();
                    updateSelectionUi();
                    showMessage(t('notFound'), 'info', 9000);
                } else if (error.status === 0 && !options?.silent) {
                    showMessage(t('networkError'), 'error');
                }
            });
    }

    /* --------------------------------------------------------------------
       Actions
       -------------------------------------------------------------------- */
    function takeTicket() {
        if (takingTicket) { return; }
        var service = selectedService();
        if (!service) {
            showMessage(t('selectHint'), 'info');
            return;
        }
        if (service.open_counters === 0) {
            showMessage(t('noCounterTake'), 'error');
            return;
        }
        if (ticketIsActive()) {
            showMessage(t('activeTicketHint'), 'info');
            return;
        }

        takingTicket = true;
        updateSelectionUi();

        apiPost('take', { service_id: service.id })
            .then(function (data) {
                adoptTicket(data.ticket, data.access_token, { scroll: true });
                showMessage(t('ticketTaken', { number: data.ticket.ticket_number }), 'success');
                return loadServices(true);
            })
            .catch(function (error) {
                if (error.code === 'existing_ticket' && error.data
                    && error.data.ticket && error.data.access_token) {
                    adoptTicket(error.data.ticket, error.data.access_token, { scroll: true });
                    showMessage(t('existingTicket'), 'info');
                    return loadServices(true);
                }
                if (error.code === 'no_counter') {
                    showMessage(t('noCounterTake'), 'error');
                    return loadServices(true);
                }
                if (error.code === 'rate_limited' || error.status === 429) {
                    showMessage(t('rateLimited'), 'error');
                    return;
                }
                if (error.status === 0) {
                    showMessage(t('networkError'), 'error');
                    return;
                }
                showMessage(t('takeError'), 'error');
            })
            .finally(function () {
                takingTicket = false;
                updateSelectionUi();
            });
    }

    function cancelTicket() {
        if (!ticket || cancelling || !ticketIsActive()) { return; }
        if (!window.confirm(t('cancelConfirm', { number: ticket.ticket_number }))) {
            return;
        }

        cancelling = true;
        els.cancelButton.disabled = true;

        apiPost('cancel', { id: ticket.id, token: ticket.token })
            .then(function () {
                clearStoredTicket();
                ticket = null;
                renderTicket();
                updateInfo();
                updateSelectionUi();
                showMessage(t('cancelSuccess'), 'success');
                return loadServices(true);
            })
            .catch(function (error) {
                if (error.code === 'ticket_state') {
                    // An agent may have just served/called it: refresh the truth.
                    return refreshTicket({ force: true, silent: true }).then(function () {
                        showMessage(t('cancelError'), 'error');
                    });
                }
                showMessage(error.status === 0 ? t('networkError') : t('cancelError'), 'error');
            })
            .finally(function () {
                cancelling = false;
                if (els.cancelButton) { els.cancelButton.disabled = false; }
            });
    }

    function newTicket() {
        clearStoredTicket();
        ticket = null;
        hideMessage();
        renderTicket();
        updateInfo();
        updateSelectionUi();
        scrollToServices();
    }

    /* --------------------------------------------------------------------
       Live information
       -------------------------------------------------------------------- */
    function updateInfo() {
        var service = selectedService();
        if (!service && ticket) {
            service = services.find(function (item) {
                return item.id === ticket.service.id;
            }) || null;
        }

        if (!service) {
            els.waitingCount.textContent = '—';
            els.openCounters.textContent = '—';
            els.infoServiceName.textContent = '\u00A0';
            return;
        }

        els.waitingCount.textContent = String(service.waiting);
        els.openCounters.textContent = String(service.open_counters);
        els.infoServiceName.textContent = service.name;
    }

    /* --------------------------------------------------------------------
       Polling
       -------------------------------------------------------------------- */
    function startPolling() {
        if (ticketTimer) { window.clearInterval(ticketTimer); }
        if (servicesTimer) { window.clearInterval(servicesTimer); }

        ticketTimer = window.setInterval(function () {
            if (!document.hidden && readStoredTicket()) {
                refreshTicket({ silent: true });
            }
        }, POLL_TICKET_MS);

        servicesTimer = window.setInterval(function () {
            if (!document.hidden) {
                loadServices(true);
            }
        }, POLL_SERVICES_MS);
    }

    /* --------------------------------------------------------------------
       Boot
       -------------------------------------------------------------------- */
    function cacheElements() {
        [
            'message', 'servicesLoading', 'noServices', 'servicesList',
            'ticketButton', 'selectionHint', 'ticketPanel', 'ticketNumber',
            'ticketService', 'ticketStatusValue', 'ticketPosition',
            'ticketEstimate', 'ticketCounter', 'ticketNotice', 'ticketTime',
            'printButton', 'cancelButton', 'newTicketButton', 'waitingCount',
            'openCounters', 'infoServiceName', 'refreshButton'
        ].forEach(function (id) {
            els[id] = document.getElementById(id);
        });
    }

    function bindEvents() {
        document.querySelectorAll('.lang-switch button').forEach(function (button) {
            button.addEventListener('click', function () {
                setLanguage(button.dataset.lang);
            });
        });

        els.ticketButton.addEventListener('click', takeTicket);
        els.cancelButton.addEventListener('click', cancelTicket);
        els.printButton.addEventListener('click', function () { window.print(); });
        els.newTicketButton.addEventListener('click', newTicket);
        els.refreshButton.addEventListener('click', function () {
            loadServices(false);
            refreshTicket({ force: true, silent: true });
        });

        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) {
                loadServices(true);
                refreshTicket({ silent: true });
            }
        });
    }

    async function init() {
        cacheElements();
        lang = getLanguage();
        applyStaticTranslations();
        bindEvents();

        await fetchCsrf();
        await loadServices(false);

        var stored = readStoredTicket();
        if (stored) {
            // Show whatever is stored immediately, then verify with the server.
            await refreshTicket({ force: true, scroll: false, silent: false });
        }

        startPolling();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
