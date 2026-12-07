/* Battle Plan Web Design — AI Chat widget (Phase 1)
 *
 * Floating launcher → chat panel. Talks to /wp-json/bp-chat/v1/message.
 * Keeps the full transcript in memory + sessionStorage (so a page nav
 * within the visit doesn't lose the conversation). Vanilla JS only.
 *
 * Config comes from the localized `bpChat` object:
 *   restUrl, company, greeting, launcher, consent, style, searchPlaceholder
 *
 * Two styles (ai_chat option 'style'):
 *   'bubble' (default) — round launcher bottom-right → pop-up panel.
 *   'search'           — a fixed search bar just above the Google review badge
 *                        (or against the bottom when there's no badge). The
 *                        first question opens the answer panel above the bar;
 *                        follow-ups are typed in the same bar.
 */
(function () {
	if (typeof bpChat === 'undefined' || !bpChat.restUrl) return;

	var root = document.getElementById('bp-chat-root');
	if (!root) return;

	var STORE_KEY = 'bp_chat_v1';
	var messages = [];          // [{role, content}] — visible transcript
	var cid = '';
	var open = false;
	var busy = false;
	var leadSent = false;
	var SEARCH = bpChat.style === 'search';

	// ---- Conversation id + restore -------------------------------------
	function loadState() {
		try {
			var saved = JSON.parse(sessionStorage.getItem(STORE_KEY) || '{}');
			if (saved.cid) cid = saved.cid;
			if (Array.isArray(saved.messages)) messages = saved.messages;
			if (saved.leadSent) leadSent = true;
		} catch (e) {}
		if (!cid) cid = 'c-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
	}
	function saveState() {
		try {
			sessionStorage.setItem(STORE_KEY, JSON.stringify({ cid: cid, messages: messages, leadSent: leadSent }));
		} catch (e) {}
	}

	// ---- DOM build ------------------------------------------------------
	var launcher, panel, log, input, sendBtn, bar;

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text != null) n.textContent = text;
		return n;
	}

	function build() {
		if (SEARCH) { buildSearch(); return; }

		launcher = el('button', 'bp-chat-launcher');
		launcher.type = 'button';
		launcher.setAttribute('aria-label', bpChat.launcher || 'Chat with us');
		launcher.innerHTML = '<span class="bp-chat-launcher-icon unique" aria-hidden="true">' +
			'<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">' +
			'<path d="M4 5h16a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9l-4 4v-4H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z" ' +
			'fill="currentColor"/></svg></span>';
		launcher.addEventListener('click', toggle);

		panel = el('div', 'bp-chat-panel');
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', (bpChat.company || 'Chat') + ' chat');

		var head = el('div', 'bp-chat-head');
		head.appendChild(el('span', 'bp-chat-title unique', bpChat.company || 'Chat'));
		head.appendChild(closeButton());

		log = el('div', 'bp-chat-log');
		log.setAttribute('aria-live', 'polite');

		var form = el('form', 'bp-chat-form');
		input = el('textarea', 'bp-chat-input');
		input.rows = 1;
		input.placeholder = 'Type your message…';
		input.setAttribute('aria-label', 'Type your message');
		input.addEventListener('input', autoGrow);
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); submit(); }
		});

		sendBtn = el('button', 'bp-chat-send', 'Send');
		sendBtn.type = 'submit';

		form.appendChild(input);
		form.appendChild(sendBtn);
		form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });

		panel.appendChild(head);
		panel.appendChild(log);
		panel.appendChild(form);
		panel.appendChild(consentNotice());

		root.appendChild(panel);
		root.appendChild(launcher);
	}

	function closeButton() {
		var close = el('button', 'bp-chat-close', '×');
		close.type = 'button';
		close.setAttribute('aria-label', 'Close chat');
		close.addEventListener('click', toggle);
		return close;
	}

	// Always-visible consent notice under the input: the SMS-consent sentence,
	// then the Privacy Policy + Terms links together on their own line below
	// (required by A2P review).
	function consentNotice() {
		var consent = el('div', 'bp-chat-consent');
		if (bpChat.consent) consent.appendChild(document.createTextNode(bpChat.consent));
		var consentLegal = el('div', 'bp-chat-consent-legal');
		if (bpChat.privacyUrl) {
			var cpa = el('a', null, 'Privacy Policy');
			cpa.href = bpChat.privacyUrl; cpa.target = '_blank'; cpa.rel = 'noopener';
			consentLegal.appendChild(cpa);
		}
		if (bpChat.privacyUrl && bpChat.termsUrl) consentLegal.appendChild(document.createTextNode(' · '));
		if (bpChat.termsUrl) {
			var cta = el('a', null, 'Terms & Conditions');
			cta.href = bpChat.termsUrl; cta.target = '_blank'; cta.rel = 'noopener';
			consentLegal.appendChild(cta);
		}
		// Testing only (battleplanweb): wipe the conversation back to a first visit.
		if (bpChat.canReset) {
			if (consentLegal.firstChild) consentLegal.appendChild(document.createTextNode(' · '));
			var clr = el('a', 'bp-chat-reset', 'Clear Chat');
			clr.href = '#';
			clr.setAttribute('role', 'button');
			clr.addEventListener('click', function (e) { e.preventDefault(); resetChat(); });
			consentLegal.appendChild(clr);
		}
		consent.appendChild(consentLegal);
		return consent;
	}

	// ---- Search-bar style ----------------------------------------------
	// Bar = magnifying glass + one-line input + submit. The answer panel (head,
	// log, consent) sits above the bar and only shows once there's a conversation.
	function buildSearch() {
		root.classList.add('bp-chat-search');

		panel = el('div', 'bp-chat-panel');
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', (bpChat.company || 'Chat') + ' answers');

		var head = el('div', 'bp-chat-head');
		head.appendChild(el('span', 'bp-chat-title unique', bpChat.company || 'Chat'));
		head.appendChild(closeButton());

		log = el('div', 'bp-chat-log');
		log.setAttribute('aria-live', 'polite');

		panel.appendChild(head);
		panel.appendChild(log);
		panel.appendChild(consentNotice());

		bar = el('div', 'bp-chat-searchbar');
		var form = el('form', 'bp-chat-search-form');
		form.setAttribute('role', 'search');

		if (bpChat.searchLabel) {
			form.classList.add('has-label');
			form.appendChild(el('div', 'bp-chat-search-label', bpChat.searchLabel));
		}
		var field = el('div', 'bp-chat-search-field');

		var icon = el('span', 'bp-chat-search-icon unique');
		icon.setAttribute('aria-hidden', 'true');
		icon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">' +
			'<circle cx="10.5" cy="10.5" r="6.5" stroke="currentColor" stroke-width="2.25"/>' +
			'<path d="M15.5 15.5 21 21" stroke="currentColor" stroke-width="2.25" stroke-linecap="round"/></svg>';

		input = el('input', 'bp-chat-input bp-chat-search-input');
		input.type = 'text';
		input.autocomplete = 'off';
		input.enterKeyHint = 'send';
		input.placeholder = bpChat.searchPlaceholder || "Can't find the answer you're looking for? Ask me.";
		input.setAttribute('aria-label', bpChat.searchLabel || input.placeholder);

		var btnText = bpChat.searchButton || 'Find Answers';
		sendBtn = el('button', 'bp-chat-search-btn');
		sendBtn.type = 'submit';
		sendBtn.setAttribute('aria-label', btnText);
		sendBtn.appendChild(el('strong', 'bp-chat-search-btn-text', btnText));
		var arrow = el('span', 'bp-chat-search-arrow unique');
		arrow.setAttribute('aria-hidden', 'true');
		arrow.innerHTML = '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">' +
			'<path d="M4 12h15M13 6l6 6-6 6" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		sendBtn.appendChild(arrow);

		field.appendChild(icon);
		field.appendChild(input);
		form.appendChild(field);
		form.appendChild(sendBtn);
		form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
		bar.appendChild(form);

		// Coming back to the bar brings the conversation back up.
		input.addEventListener('focus', function () { if (messages.length && !open) toggle(); });

		setupReveal(); // before the bar is in the page, so the hidden state doesn't animate in
		root.appendChild(panel);
		root.appendChild(bar);

		placeSearchBar();
		armReveal();
		window.addEventListener('resize', placeSearchBar);
		window.addEventListener('load', placeSearchBar);
		if (window.ResizeObserver) {
			var ro = new ResizeObserver(placeSearchBar);
			ro.observe(bar);
			var badge = document.querySelector('.wp-google-badge');
			if (badge) ro.observe(badge);
		}
	}

	// ---- Reveal ----
	// The bar first sits in the page itself, just under the main content
	// (before Page Bottom). When the visitor scrolls it up to the middle of the
	// screen, it comes loose there and falls to its docked spot at the bottom.
	// If they haven't reached it after searchRevealDelay seconds: when it's on
	// screen it falls from where it is; otherwise it fades + scales in at screen
	// center, holds a moment, then falls. Once per visit — later pages (and an
	// existing conversation) show it docked.
	//
	// "In the page" = a spacer after #wrapper-content holds the room, and the bar
	// (still inside #bp-chat-root, so its styles + site overrides apply) is
	// absolutely positioned over it, so it scrolls natively with no JS syncing.
	var REVEAL_IN = 500, REVEAL_HOLD = 700, INFLOW_GAP = 24;
	var revealState = '', revealTimer = null, spacer = null;

	function revealSeen() {
		try { return !!sessionStorage.getItem(STORE_KEY + '_revealed'); } catch (e) { return false; }
	}

	// Called before the bar is in the page, so the starting state never animates.
	function setupReveal() {
		var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (bpChat.searchReveal === false || revealSeen() || messages.length || still) return;

		var host = document.getElementById('wrapper-content');
		if (host && host.parentNode) {
			spacer = el('div', 'bp-chat-search-spacer');
			spacer.setAttribute('aria-hidden', 'true');
			host.parentNode.insertBefore(spacer, host.nextSibling);
			revealState = 'inflow';
		} else {
			revealState = 'wait';
		}
		root.classList.add('bp-chat-reveal-' + revealState);
	}

	// Called once the bar is in the page.
	function armReveal() {
		if (!revealState) return;
		revealTimer = setTimeout(onRevealTimer, (bpChat.searchRevealDelay || 15) * 1000);
		if (revealState !== 'inflow') return;
		syncInflow();
		window.addEventListener('scroll', onRevealScroll, { passive: true });
		window.addEventListener('resize', syncInflow);
		window.addEventListener('load', syncInflow);
		if (window.ResizeObserver) new ResizeObserver(syncInflow).observe(document.body); // content above can grow (images, embeds)
	}

	// Keep the spacer sized to the bar and the bar laid over the spacer.
	function syncInflow() {
		if (revealState !== 'inflow' || !spacer) return;
		spacer.style.height = (bar.offsetHeight + INFLOW_GAP * 2) + 'px';
		var parent = bar.offsetParent || document.body;
		bar.style.top = Math.round(spacer.getBoundingClientRect().top + INFLOW_GAP - parent.getBoundingClientRect().top) + 'px';
	}

	function onRevealScroll() {
		if (revealState !== 'inflow') return;
		var r = bar.getBoundingClientRect();
		if (r.top + r.height / 2 > window.innerHeight / 2) return; // not up to the middle yet
		if (r.bottom > 0) fallFrom(r.top);                      // reached the middle → fall from there
		else centerReveal();                                     // flew past it in one flick
	}

	function onRevealTimer() {
		if (revealState === 'inflow') {
			var r = bar.getBoundingClientRect();
			if (r.bottom > 0 && r.top < window.innerHeight) { fallFrom(r.top); return; } // on screen: drop from there
		}
		centerReveal();
	}

	function endReveal() {
		revealState = '';
		clearTimeout(revealTimer);
		window.removeEventListener('scroll', onRevealScroll);
		window.removeEventListener('resize', syncInflow);
		try { sessionStorage.setItem(STORE_KEY + '_revealed', '1'); } catch (e) {}
	}

	// Switch the bar to fixed without moving it, then let it fall to the dock.
	function fallFrom(top) {
		endReveal();
		placeSearchBar();
		var docked = window.innerHeight - (parseFloat(root.style.getPropertyValue('--bp-chat-search-bottom')) || 0) - bar.offsetHeight;
		bar.style.transition = 'none';
		root.classList.remove('bp-chat-reveal-inflow');
		bar.style.top = '';
		bar.style.transform = 'translateY(' + Math.round(top - docked) + 'px)';
		void bar.offsetHeight;
		bar.style.transition = '';
		bar.style.transform = ''; // → CSS transform: none, with the drop easing
		closeSpacer();
	}

	// Fade + scale in at screen center, hold, then fall.
	function centerReveal() {
		endReveal();
		closeSpacer();
		placeSearchBar();
		bar.style.transition = 'none';
		bar.style.top = '';
		root.classList.remove('bp-chat-reveal-inflow');
		root.classList.add('bp-chat-reveal-wait');
		void bar.offsetHeight;
		bar.style.transition = '';
		requestAnimationFrame(function () {
			root.classList.remove('bp-chat-reveal-wait');
			root.classList.add('bp-chat-reveal-center');
			setTimeout(function () { root.classList.remove('bp-chat-reveal-center'); }, REVEAL_IN + REVEAL_HOLD);
		});
	}

	// Close the bar's room in the page: animated when on screen, instant when not.
	function closeSpacer() {
		if (!spacer) return;
		var s = spacer, r = s.getBoundingClientRect();
		spacer = null;
		if (r.bottom > 0 && r.top < window.innerHeight) {
			s.classList.add('is-closing');
			void s.offsetHeight;
			s.style.height = '0px';
			setTimeout(function () { s.remove(); }, 650);
		} else {
			s.remove();
		}
	}

	// Sit on top of the Google review badge (or the bottom edge when there's
	// none / it's hidden), and pad the footer so the bar never covers it.
	var colophonPad = null;
	function placeSearchBar() {
		var badge = document.querySelector('.wp-google-badge');
		var badgeH = badge && getComputedStyle(badge).display !== 'none' ? badge.offsetHeight : 0;
		var barH = bar.offsetHeight;
		root.style.setProperty('--bp-chat-search-bottom', badgeH + 'px');
		root.style.setProperty('--bp-chat-search-bar-h', barH + 'px');
		// Distance from the docked spot up to dead center of the screen (used by the reveal).
		root.style.setProperty('--bp-chat-search-lift', Math.max(0, Math.round(window.innerHeight / 2 - badgeH - barH / 2)) + 'px');

		var colophon = document.getElementById('colophon');
		if (colophon) {
			if (colophonPad === null) colophonPad = parseFloat(getComputedStyle(colophon).paddingBottom) || 0;
			colophon.style.setProperty('padding-bottom', Math.round(colophonPad + barH) + 'px', 'important');
		}
	}

	// ---- Rendering ------------------------------------------------------
	function addBubble(role, text) {
		var wrap = el('div', 'bp-chat-msg bp-chat-' + role);
		wrap.appendChild(role === 'assistant' ? linkify(text) : el('div', 'bp-chat-bubble', text));
		log.appendChild(wrap);
		log.scrollTop = log.scrollHeight;
		return wrap;
	}

	// Assistant text → bubble with real links. The model writes [Page name](url);
	// a bare URL that slips through is linked too. Built with DOM nodes (never
	// innerHTML) and only http(s) or on-site "/" URLs, so replies can't inject markup.
	// A US phone number (group 4) becomes the same link [get-biz info="phone-link"] prints.
	var LINK_RE = /\[([^\]\n]+)\]\(([^)\s]+)\)|(https?:\/\/[^\s<]+[^\s<.,;:!?)'"])|((?:\+?1[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]\d{4})(?!\d)/g;

	function linkify(text) {
		var b = el('div', 'bp-chat-bubble');
		var s = String(text == null ? '' : text), last = 0, m;
		LINK_RE.lastIndex = 0;
		while ((m = LINK_RE.exec(s))) {
			if (m[4]) {
				var digits = m[4].replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '');
				if (digits.length !== 10 || (m.index > 0 && /\d/.test(s.charAt(m.index - 1)))) continue;
				if (m.index > last) b.appendChild(document.createTextNode(s.slice(last, m.index)));
				b.appendChild(phoneLink(digits, m[4]));
				last = LINK_RE.lastIndex;
				continue;
			}
			var url = m[2] || m[3], label = m[1] || m[3];
			if (!/^(https?:\/\/|\/(?!\/))/i.test(url)) continue; // leave anything else as plain text
			if (m.index > last) b.appendChild(document.createTextNode(s.slice(last, m.index)));
			b.appendChild(chatLink(url, label));
			last = LINK_RE.lastIndex;
		}
		if (last < s.length) b.appendChild(document.createTextNode(s.slice(last)));
		return b;
	}

	// Same markup + class as [get-biz info="phone-link"], so site CSS styles it the same.
	// The business's own number shows in its usual format. script-tracking.js binds
	// .track-clicks only at page load, so this link fires its own conversion.
	function phoneLink(digits, written) {
		var biz = String(bpChat.phone || ''), label = written;
		if (biz && biz.replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '') === digits) label = biz;
		var a = el('a', 'phone-link track-clicks', label);
		a.href = 'tel:1-' + digits;
		a.setAttribute('data-action', 'phone-call');
		a.addEventListener('click', function () {
			if (typeof gtag === 'function') gtag('event', 'unlock_achievement', { achievement_id: 'conversion-phone-call' });
			if (typeof window.bpTrackLead === 'function') window.bpTrackLead('phone_click', { link_type: 'phone-call' });
		});
		return a;
	}

	function chatLink(url, label) {
		var a = el('a', 'bp-chat-link', label);
		a.href = url;
		if (a.host && a.host !== location.host) {
			a.target = '_blank'; a.rel = 'noopener';
		} else {
			// Same site: navigate in place and reopen the chat on the next page.
			a.addEventListener('click', function () {
				try { sessionStorage.setItem(STORE_KEY + '_open', '1'); } catch (e) {}
			});
		}
		return a;
	}

	function renderAll() {
		log.innerHTML = '';
		// Greeting is always shown first. It's UI-only — never pushed into `messages`,
		// so it's never sent to the API — then any stored transcript follows.
		// The search bar skips it: the visitor's own question opens the panel.
		if (!SEARCH) addBubble('assistant', greetingText());
		messages.forEach(function (m) { addBubble(m.role, m.content); });
	}

	// The opening bubble. Supports a {greeting} token that resolves to a
	// time-of-day salutation from the visitor's local clock.
	function greetingText() {
		var g = bpChat.greeting || 'Hi! How can I help you today?';
		if (g.indexOf('{greeting}') !== -1) {
			var h = new Date().getHours();
			var part = h < 12 ? 'Good morning' : (h < 18 ? 'Good afternoon' : 'Good evening');
			g = g.replace(/\{greeting\}/g, part);
		}
		return g;
	}

	// ---- Consent card (explicit SMS opt-in) ----------------------------
	// Shown when the server signals request_consent. The visitor must tap Yes
	// before any text is sent — the click is the A2P-verifiable opt-in. The
	// phone number lives server-side, so the card only carries the choice.
	function showConsentCard() {
		var wrap = el('div', 'bp-chat-msg bp-chat-assistant');
		var card = el('div', 'bp-chat-consent-card');

		card.appendChild(el('p', 'bp-chat-consent-disclosure', bpChat.textConsent || ''));

		if (bpChat.privacyUrl || bpChat.termsUrl) {
			var links = el('p', 'bp-chat-consent-links');
			if (bpChat.privacyUrl) {
				var a = el('a', null, 'Privacy Policy');
				a.href = bpChat.privacyUrl; a.target = '_blank'; a.rel = 'noopener';
				links.appendChild(a);
			}
			if (bpChat.privacyUrl && bpChat.termsUrl) links.appendChild(document.createTextNode(' · '));
			if (bpChat.termsUrl) {
				var t = el('a', null, 'Terms');
				t.href = bpChat.termsUrl; t.target = '_blank'; t.rel = 'noopener';
				links.appendChild(t);
			}
			card.appendChild(links);
		}

		var btns = el('div', 'bp-chat-consent-btns');
		var yes = el('button', 'bp-chat-consent-yes', bpChat.consentYes || 'Yes, text me');
		var no  = el('button', 'bp-chat-consent-no', bpChat.consentNo || 'No thanks');
		yes.type = 'button'; no.type = 'button';
		btns.appendChild(yes); btns.appendChild(no);
		card.appendChild(btns);

		wrap.appendChild(card);
		log.appendChild(wrap);
		log.scrollTop = log.scrollHeight;

		function choose(choice) {
			yes.disabled = true; no.disabled = true;
			fetch(bpChat.consentUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify({ cid: cid, choice: choice })
			})
				.then(function (r) { return r.json(); })
				.then(function (j) {
					wrap.remove();
					if (j && j.reply) {
						messages.push({ role: 'assistant', content: j.reply });
						addBubble('assistant', j.reply);
						saveState();
					}
				})
				.catch(function () {
					wrap.remove();
					addBubble('assistant', 'Sorry — something went wrong. Please call us instead.');
				});
		}
		yes.addEventListener('click', function () { choose('yes'); });
		no.addEventListener('click', function () { choose('no'); });
	}

	function showTyping() {
		var wrap = el('div', 'bp-chat-msg bp-chat-assistant bp-chat-typing');
		var b = el('div', 'bp-chat-bubble');
		b.innerHTML = '<span class="bp-chat-typing-dot unique"></span><span class="bp-chat-typing-dot unique"></span><span class="bp-chat-typing-dot unique"></span>';
		wrap.appendChild(b);
		log.appendChild(wrap);
		log.scrollTop = log.scrollHeight;
		return wrap;
	}

	// ---- Behavior -------------------------------------------------------
	function toggle() {
		open = !open;
		root.classList.toggle('bp-chat-open', open);
		if (open) {
			// Auto-focus on desktop only. On touch devices this forces the
			// on-screen keyboard up and pushes the greeting out of view — let
			// the visitor read the greeting and tap the box when they're ready.
			if (window.matchMedia && window.matchMedia('(pointer: fine)').matches) {
				setTimeout(function () { input.focus(); }, 50);
			}
		}
	}

	function autoGrow() {
		if (SEARCH) return; // one-line input
		input.style.height = 'auto';
		input.style.height = Math.min(input.scrollHeight, 120) + 'px';
	}

	function setBusy(state) {
		busy = state;
		sendBtn.disabled = state;
		input.disabled = state;
	}

	function submit() {
		if (busy) return;
		var text = input.value.trim();
		if (!text) return;

		input.value = '';
		autoGrow();

		messages.push({ role: 'user', content: text });
		addBubble('user', text);
		saveState();
		if (SEARCH && !open) toggle();

		setBusy(true);
		var typing = showTyping();

		fetch(bpChat.restUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({ cid: cid, messages: messages })
		})
			.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
			.then(function (res) {
				typing.remove();
				if (!res.ok || !res.j || !res.j.reply) {
					var msg = (res.j && res.j.error) ? res.j.error : 'Sorry — something went wrong. Please call us instead.';
					addBubble('assistant', msg);
					return;
				}
				messages.push({ role: 'assistant', content: res.j.reply });
				addBubble('assistant', res.j.reply);
				if (res.j.lead_sent) leadSent = true;
				saveState();
				// The AI asked the visitor to opt in to texts — show the consent card.
				if (res.j.request_consent) showConsentCard();
			})
			.catch(function () {
				typing.remove();
				addBubble('assistant', 'Sorry — I could not reach the server. Please call us instead.');
			})
			.finally(function () {
				setBusy(false);
				input.focus();
			});
	}

	// New conversation id + empty transcript, as if the visitor just arrived.
	function resetChat() {
		try {
			sessionStorage.removeItem(STORE_KEY);
			sessionStorage.removeItem(STORE_KEY + '_open');
			sessionStorage.removeItem(STORE_KEY + '_revealed'); // replay the reveal on the next page load
		} catch (e) {}
		messages = [];
		leadSent = false;
		cid = 'c-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
		saveState();
		renderAll();
		input.value = '';
		autoGrow();
		if (SEARCH && open) toggle(); // search bar: back to just the bar
	}

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	// ---- Init -----------------------------------------------------------
	loadState();
	build();
	renderAll(); // paint the greeting (or restored transcript) up front

	// Came here from a same-site link in the chat → pick up where they left off.
	try {
		if (sessionStorage.getItem(STORE_KEY + '_open')) {
			sessionStorage.removeItem(STORE_KEY + '_open');
			toggle();
		}
	} catch (e) {}
})();
