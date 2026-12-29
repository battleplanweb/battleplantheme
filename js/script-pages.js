document.addEventListener("DOMContentLoaded", function () {
	"use strict";

	// Raw Script: Pages

	/*--------------------------------------------------------------
 >>> TABLE OF CONTENTS:
 ----------------------------------------------------------------
 # Basic site functions
 # Automated processes
 # DOM level functions
 # Set up sidebar
 # Set up animation
 # Set up pages
 # Screen resize
 # ADA compliance
 --------------------------------------------------------------*/


	/*--------------------------------------------------------------
   # Basic site functionality
   --------------------------------------------------------------*/

	window.bp_page = getObject('#page');

	// Determine whether or not to leave space for mobile menu header
	window.mobileMenuBarH = function () {
		const bar = document.getElementById('mobile-menu-bar');
		return getDeviceW() > mobileCutoff || !bar ? 0 : bar.offsetHeight;
	};

	// Get "slug" of current webpage
	window.getSlug = function () {
		const pathSegments = window.location.pathname.split('/');
		return pathSegments.length > 1 ? pathSegments[1] : null;
	};


	// Get variable from page's URL
	window.getUrlVar = function (key) {
		const urlParams = new URLSearchParams(window.location.search);
		return urlParams.get(key);
	};


	// Map "enter key" to mouse button click (for logo, or any div that is not inherently clickable)
	window.keyPress = function (trigger) {
		const elementObj = getObject(trigger);
		if (elementObj) {
			elementObj.addEventListener('keyup', function (event) {
				if (event.key === 'Enter') {
					this.click();
				}
			});
		}
	};


	// Create a "home link" for an element, including the header's .logo element
	window.linkHome = function (elementSel) {
		keyPress(elementSel);

		getObjects(elementSel).forEach(elementObj => {
			setAttributes(elementObj, {
				'tabindex': '0',
				'role': 'button',
				'aria-label': 'Return to Home Page'
			});
			setStyles(elementObj, {
				'cursor': 'pointer'
			});
			elementObj.addEventListener('click', () => window.location = "/");
			getObjects('img', elementObj).forEach(img => setAttributes(img, { 'aria-hidden': 'true' }));
		});
	};

	linkHome('.logo');


	// Copy one element's classes to an outer div
	window.copyClasses = function (copyTo, copyFrom = "img, iframe", additional = "") {
		getObjects(copyTo).forEach(elementObj => {
			getObjects(copyFrom, elementObj).forEach(child => {
				const classes = child.className.split(' ').filter(cls => cls.trim() !== '');
				elementObj.classList.add(...classes);
			});

			if (additional.trim()) {
				elementObj.classList.add(additional);
			}
		});
	};

	// Find & Replace text or html in a Div
	window.replaceText = function (elementSel, find, replace, type = "text", all = false) {
		if (all === true || all === 'true') {
			find = new RegExp(find, "gi");
		}

		getObjects(elementSel).forEach(elementObj => {
			if (type === "text") {
				if (find !== "") {
					elementObj.textContent = elementObj.textContent.replace(find, replace);
				} else {
					elementObj.textContent = replace;
				}
			} else {
				if (find !== "") {
					elementObj.innerHTML = elementObj.innerHTML.replace(find, replace);
				} else {
					elementObj.innerHTML = replace;
				}
			}
		});
	};


	// Add stroke to text & transparent objects
	window.addStroke = function (elementSel, width, topColor, bottomColor, leftColor, rightColor, text = 'true') {
		let shadow = "",
			steps = 16,
			spacing = width - 1;
		leftColor = leftColor || topColor;
		bottomColor = bottomColor || topColor;
		rightColor = rightColor || bottomColor;

		for (let i = 0; i < steps; i++) {
			const angle = (i * 2 * Math.PI) / steps;
			const cos = Math.round(10000 * Math.cos(angle)) / 10000;
			const sin = Math.round(10000 * Math.sin(angle)) / 10000;
			let color = cos <= 0 && sin <= 0 ? topColor :
				cos >= 0 && sin >= 0 ? bottomColor :
					cos <= 0 && sin >= 0 ? leftColor : rightColor;

			const position = `calc(${width}px * ${cos}) calc(${width}px * ${sin})`;
			if (text === 'true') {


				shadow += `${position} 0 ${color}`;
				if (i < (steps - 1)) shadow += ", ";
			} else {
				shadow += `drop-shadow(${position} 0 ${color}) `;
			}
		}

		function getFxStyleSheet() {
			let style = document.getElementById('js-text-fx-style');
			if (!style) {
				style = document.createElement('style');
				style.id = 'js-text-fx-style';
				document.head.appendChild(style);
			}
			return style.sheet;
		}

		const styleSheet = getFxStyleSheet();
		document.documentElement.style.setProperty('--js-text-fx-width', width);


		// Select the element and add the appropriate class
		getObjects(elementSel).forEach(element => {
			if (text === 'true') {
				const rule = `.js-text-fx-shadow { text-shadow: ${shadow}; }`;
				if (![...styleSheet.cssRules].some(r => r.cssText === rule)) {
					styleSheet.insertRule(rule, styleSheet.cssRules.length);
				}
				element.classList.add('js-text-fx-shadow');
			} else {
				const rule = `.js-text-fx-filter { filter: ${shadow}; }`;
				if (![...styleSheet.cssRules].some(r => r.cssText === rule)) {
					styleSheet.insertRule(rule, styleSheet.cssRules.length);
				}
				element.classList.add('js-text-fx-filter');
			}
		});
	};


	// Handle locking divs to top of screen on scroll
	let lockedDivs = [];

	const checkFixedEls = ['#page > #desktop-navigation', '#masthead > #desktop-navigation', '.top-strip', '#masthead'];

	// Push the next non-fixed sibling down by the height of any always-fixed
	// header element so content isn't hidden behind it. Re-runs on `load` (after
	// images settle the masthead's real height) and on `resize` (responsive
	// breakpoints may change which element is fixed or how tall it is).
	function applyFixedHeaderOffset() {
		const fixedElement = checkFixedEls.map(selector => getObject(selector))
			.find(el => el && getComputedStyle(el).position === 'fixed');

		if (!fixedElement) return;

		const targetElement = fixedElement.matches('#page > #desktop-navigation')
			? getObject('#masthead')
			: fixedElement.nextElementSibling;

		if (targetElement) {
			targetElement.style.marginTop = `${fixedElement.offsetHeight}px`;
		}
	}

	applyFixedHeaderOffset();
	window.addEventListener('load',   applyFixedHeaderOffset);
	window.addEventListener('resize', applyFixedHeaderOffset);


	window.lockDiv = function (elementSel, triggerSel = null, triggerAdj = 0, docFlow = true, positionAdj = 0) {
		const elementObj = getObject(elementSel);

		if (!elementObj) { return; }

		let triggerObj = triggerSel ? getObject(triggerSel) : elementObj.nextElementSibling;

		if (!triggerObj || !isDisplayed(triggerObj)) {
			triggerObj = elementObj.parentNode ? elementObj.parentNode.nextElementSibling : null;
		}

		if (!triggerObj) { return; }

		if (docFlow !== true) {
			elementObj.classList.add("no-doc-flow");
		}

		const divData = {
			elementObj,
			triggerObj,
			triggerAdj,
			lockPos: positionAdj
		};

		if (!lockedDivs.some(d => d.elementObj === elementObj)) {
			lockedDivs.push(divData);
		}
	}


	window.lockAlign = function () {
		const stuckEls = getObjects('.stuck');

		if (!stuckEls.length) {
			if (bp_page) bp_page.style.paddingTop = "0px";
			return;
		}

		let currentPosition = mobileMenuBarH(),
			pagePadding = 0;

		// Read all heights first
		const stuckHeights = stuckEls.map(stuck => stuck.offsetHeight);

		// Then write
		stuckEls.forEach((stuck, i) => {
			const data = lockedDivs.find(d => d.elementObj === stuck);
			if (!data) return;
			currentPosition += data.lockPos || 0;
			stuck.style.top = `${currentPosition}px`;
			currentPosition += stuckHeights[i];
			if (!stuck.classList.contains('no-doc-flow')) {
				pagePadding += stuckHeights[i];
			}
			});

		if (bp_page) bp_page.style.paddingTop = pagePadding + "px";
	};

	// A nav that locks re-lays-out: .stuck flips it to position:fixed with its own max-width, and
	// .menu-with-logo.stuck pushes .flex over by 100px. That changes the parent <li> widths (and the
	// drop-down's own min-width:100%) that centerSubNav() measured at load, so every ul.sub-menu keeps
	// a stale inline `left` and hangs off-centre until the next resize. Re-centre on the stuck toggle,
	// then again once the 0.4s .menu-with-logo transition has settled so the final widths are used.
	let reCenterTimer = null;

	window.reCenterSubNav = function () {
		// Undefined on mobile — script-desktop.js self-gates on window.bpIsMobile and returns early.
		if (typeof centerSubNav !== 'function') { return; }

		requestAnimationFrame(centerSubNav);
		clearTimeout(reCenterTimer);
		reCenterTimer = setTimeout(centerSubNav, 450);
	};


	window.lockMenu = function () {
		lockDiv('#desktop-navigation');
	};

	window.controlLockedDivs = function () {
		let lockedH = 0;

		// Batch reads first
		const snapshots = lockedDivs.map(divData => ({
			divData,
			triggerTop: divData.triggerObj.offsetTop,
			elementH: divData.elementObj.offsetHeight,
			isStuck: divData.elementObj.classList.contains('stuck'),
		}));

		// Then writes
		snapshots.forEach(({ divData, triggerTop, elementH, isStuck }) => {
			lockedH += divData.lockPos;
			divData.pageY = window.pageYOffset + lockedH;

			const triggerPos = triggerTop - elementH - divData.triggerAdj;

			if (divData.pageY >= triggerPos) {
				if (!isStuck) {
					divData.elementObj.classList.add("stuck");
					divData.elementObj.style.top = lockedH + "px";
					lockAlign();
					reCenterSubNav();
				}
			} else {
				if (isStuck) {
					divData.elementObj.classList.remove("stuck");
					if (!divData.elementObj.classList.contains('fixed-at-load')) {
						divData.elementObj.style.top = "unset";
					}
					lockAlign();
					reCenterSubNav();
				}
			}
			lockedH += elementH;
		});
	 };


	// Scroll handling (controlLockedDivs + debounced lockAlign/toggleScrollTop) is centralized in
	// script-fire-off.js's rAF-throttled scrollFunc — no separate listener here, to avoid running
	// this work twice per scroll.


	// Lock #colophon under rest of content
	window.lockColophon = function () {
		const colophonObj = getObject('#colophon');
		if (!colophonObj) return;

		// Batch reads first
		const colophonH = colophonObj.offsetHeight;
		const badge = getObject('.wp-gr.wp-google-badge');
		const badgeH = badge ? badge.offsetHeight : 0;

		// Then writes
		if (colophonH < getDeviceH() && !getObject('body').classList.contains('background-image')) {
			const pageObj = colophonObj.previousElementSibling;
			pageObj.style.marginBottom = colophonH + "px";
			setStyles(colophonObj, {
				position: 'fixed',
				bottom: `${badgeH}px`,
				width: '100%',
				zIndex: 1
			});
		}
	 };


	// Animate the automated scrolling to section of content
	window.animateScroll = function (targetSel, topSpacer = 0) {
		let targetObj = targetSel;
		let padding = 0.25;       // was 0.15, but reversed for faq page -- not sure how this will impact Trailside

		if (typeof targetSel === 'string') {
			// A hash isn't necessarily a valid selector - Google Translate leaves
			// #googtrans(en|es) in the URL - and querySelector throws on those.
			try {
				targetObj = getObject(targetSel);
			} catch (e) {
				return;
			}

			padding = targetSel.startsWith('#') ? 0.15 : padding;
		}

		if (targetObj && targetSel !== "#tab-description") {
			setTimeout(() => {
				const offset = window.innerHeight * padding;
				const targetRect = targetObj.getBoundingClientRect();
				const targetPos = window.scrollY + targetRect.top - offset - topSpacer;

				window.scroll({
					top: targetPos,
					behavior: 'smooth'
				});
			}, 100);
		}
	};


	// When linking to a #hash, scroll down to ensure it isn't obscurred by locked elements
	if (window.location.hash) {
		setTimeout(() => { animateScroll(window.location.hash); }, 1000);
	}


	// Toggle visibility of scroll-up and scroll-down buttons
	window.toggleScrollTop = function () {
		getObjects('.scroll-top').forEach(button => {
			if (window.pageYOffset >= window.innerHeight) {
				button.classList.add('visible');
			} else {
				button.classList.remove('visible');
			}
		});
	}

		; (() => {
			const buttons = getObjects('.scroll-down');

			const fadeOut = () => {
				buttons.forEach(btn => {
					btn.style.opacity = 0;
					btn.addEventListener('transitionend', () => {
						btn.style.display = 'none';
					}, { once: true });
				});
			};

			// Fade on click
			buttons.forEach(btn => btn.addEventListener('click', fadeOut));

			// Fade on scroll
			window.addEventListener('scroll', fadeOut, { passive: true });
		})();

	//Find screen position of element
	window.getPosition = function (elementSel, neededPos = 'top', scope = 'window') {
		const elementObj = elementSel?.nodeType === 1
			? elementSel
			: getObject(elementSel);
		if (!elementObj) return;
		const rect = elementObj.getBoundingClientRect();
		const conW = rect.width;
		const conH = rect.height;
		let getLeft = rect.left + window.scrollX;
		let getTop = rect.top + window.scrollY;
		let getBottom = getTop + conH;
		let getRight = getLeft + conW;
		let getCenterX = getLeft + conW / 2;
		let getCenterY = getTop + conH / 2;

		if (scope !== 'window' && scope !== 'screen') {
			const scopeObj = getObject(scope);
			if (!scopeObj) return;
			const scopeRect = scopeObj.getBoundingClientRect();
			const scopeLeft = scopeRect.left + window.scrollX;
			const scopeTop = scopeRect.top + window.scrollY;
			getLeft -= scopeLeft;
			getTop -= scopeTop;
			getBottom -= scopeTop;
			getRight -= scopeLeft;
			getCenterX -= scopeLeft;
			getCenterY -= scopeTop;
		}

		switch (neededPos.toLowerCase()) {
			case 'left': case 'l': return getLeft;
			case 'top': case 't': return getTop;
			case 'bottom': case 'b': return getBottom;
			case 'right': case 'r': return getRight;
			case 'centerx': case 'center-x': return getCenterX;
			case 'centery': case 'center-y': return getCenterY;
			default: return null;
		}
	};


	// Filter archive page based on parameters, tags, URL variable, etc.  // Mill Pond Retrievers
	window.filterArchives = function (field = "", elementSel = ".section.archive-content", column = ".col-archive", speed = 300) {
		getObjects(elementSel).forEach(element => {
			element.style.opacity = '0';
			element.style.transition = `opacity ${speed}ms ease-in-out`;

			setTimeout(() => {
				getObjects(column).forEach(col => {
					if (field === "" || field === null) {
						col.style.display = '';
					} else {
						if (col.classList.contains(field)) {
							col.style.display = '';
						} else {
							col.style.display = 'none';
						}
					}
					col.style.clear = 'none';
				});

				element.style.opacity = '1';
			}, speed);
		});
	};


	/* Deprecated 4/22/2024 - not in use
	// Handle the post filter button [get-filter-btn]
	   $(".filter-btn").click(function() {
		   var thisBtn = $(this), url = "?"+thisBtn.attr('data-url')+"=", flag = false;
		   $("input:checkbox[name=choice]:checked").each(function() {
			   if ( !flag ) {
				   url  = url + $(this).val();
				   flag = true;
			   } else {
				   url = url  + "," + $(this).val();
			   }
		   });
		   window.location = url;
	   });
   */


	// Tabbed Content - control changing and animation of tabbed content
	keyPress('ul.tabs li');
	const ul_tabs = getObjects('ul.tabs li'),
		tab_contents = getObjects('.tab-content');

	ul_tabs.forEach(tab => tab.classList.add('tab-button'));

	ul_tabs.forEach(tab_click => {
		tab_click.addEventListener('click', () => {
			const tab_id = tab_click.getAttribute('data-tab'),
				target_section = getObject(`.tab-content-holder section#${tab_id}`),
				fadeSpeed = 150;

			ul_tabs.forEach(tab_click => tab_click.classList.remove('current'));
			tab_click.classList.add('current');

			tab_contents.forEach(content => {
				content.style.transition = `opacity ${fadeSpeed}ms`;
				content.style.opacity = 0;
				setTimeout(() => content.style.display = 'none', fadeSpeed);
			});

			setTimeout(() => {
				target_section.style.opacity = 0;
				target_section.style.transition = `opacity ${fadeSpeed}ms`;
				target_section.style.display = 'block';
				target_section.style.opacity = 1;
			}, fadeSpeed);
		});
	});


	/* Deprecated 4/22/2024 - removed, as it is not in use
	// Prepare data for javascript that was encodded in PHP
	   window.prepareJSON = function (data) {
		   data = data.replace(/%7B/g, '{').replace(/%7D/g, '}').replace(/%22/g, '"').replace(/%3A/g, ':').replace(/%2C/g, ',');
		   return $.parseJSON(data);
	   };
   */


	// Cover container with direct sibling, then slide sibling out of the way to reveal container
	window.revealDiv = function (elementSel, delay = 0, speed = 1000, offset = "0%") {

		offset = parseInt(offset) / 100;
		const elementObj = getObject(elementSel);
		if (!elementObj) return;

		const nextElemObj = elementObj.nextElementSibling;
		if (!nextElemObj) return;

		// 1. Set initial hidden state with no transition
		const h = elementObj.offsetHeight;
		nextElemObj.style.transitionProperty = 'transform';
		nextElemObj.style.transitionDuration = '0ms';
		nextElemObj.style.transform = `translateY(-${h}px)`;

		setTimeout(() => {

			// 2. Re-enable transition BEFORE observing
			nextElemObj.style.transitionDuration = `${speed}ms`;

			const observer = new IntersectionObserver((entries) => {
				entries.forEach(entry => {
					if (!entry.isIntersecting) return;

					// 3. Reveal by returning to zero
					nextElemObj.style.transform = 'translateY(0)';

					observer.unobserve(entry.target);
					observer.disconnect();
				});
			}, {
				root: null,
				rootMargin: '0px',
				threshold: offset
			});

			observer.observe(elementObj);

		}, delay);
	};

	/*--------------------------------------------------------------
   # Automated processes
   --------------------------------------------------------------*/

	// Add strip-elem class to strip elements
	document.querySelectorAll('.top-strip, .divider-strip, .logo-strip, .site-info').forEach(el => {
		el.classList.add('strip-elem');
	});

	// Add secondary-box class to sidebar/widget boxes
	document.querySelectorAll('.sidebar-box, .widget-box').forEach(el => {
		el.classList.add('secondary-box');
	});

	// Set up American Standard logo to link to American Standard website.
	// Scoped selector lets the browser filter — no full scan of every <img> on the page.
	getObjects('img[src*="hvac-american-standard/american-standard"]').forEach(img => {
		const anchor = document.createElement('a');
		setAttributes(anchor, {
			'href': 'https://www.americanstandardair.com/',
			'target': '_blank',
			'rel': 'noreferrer'
		});

		img.parentNode.insertBefore(anchor, img);
		anchor.appendChild(img);
	});


	// Move an image's alignment class up to its <figure> wrapper, so the figure
	// becomes the aligned/floated element and its 2em margin isn't trapped inside
	// the figure. Classes are already align-* here (final_output rewrites
	// aligncenter -> align-center). Removing it from the image drops it back to the
	// base "img { display:block; margin:0 auto }" rule, so centering is preserved;
	// the existing ".align-left img / .align-right img { float:none }" rule keeps
	// the inner image from double-floating in the left/right cases.
	getObjects('figure > img').forEach(img => {
		['align-left', 'align-right', 'align-center'].forEach(cls => {
			if (img.classList.contains(cls)) {
				img.parentElement.classList.add(cls);
				img.classList.remove(cls);
			}
		});
	});


	// Make sure form inputs have id, so that they can be correctly linked to labels.
	//
	// ONLY when one is missing. This used to assign unconditionally, which did the
	// opposite of what it says on inputs that already had an id: <input id="sp-co-email"
	// name="email"> became id="email", orphaning the label's for="sp-co-email" and
	// breaking every getElementById() pointing at it. The store's checkout lost its
	// email field that way — and because the lookup returned null rather than throwing,
	// the page simply stopped working with nothing in the console. Any input whose id
	// and name differ on purpose (the Scheduling module has dozens) was affected.
	getObjects('input[name]').forEach(input => {
		if (!input.id) input.id = input.name;
	});


	// Set value of checkboxes in cases where you don't want the value to show on screen (for a check to consent form)
	getObjects('.form-input[data-value]').forEach(el => {
		const cb = getObject('input[type="checkbox"]', el);
		cb && !cb.value ? cb.value = el.dataset.value : null;
	});


	// Duplicate menu button text onto the button BG
	getObjects('#desktop-navigation ul.main-menu > li > a').forEach(link => {
		const buttonOver = document.createElement('div');
		const buttonUnder = document.createElement('div');
		buttonOver.classList.add('menu-btn-over');
		buttonUnder.classList.add('menu-btn-under');
		buttonOver.innerHTML = link.innerHTML;
		link.parentNode.insertBefore(buttonOver, link);
		link.parentNode.insertBefore(buttonUnder, link.nextSibling);
	});


/*--------------------------------------------------------------
   # DOM level functions
   --------------------------------------------------------------*/

	// Clone div and move the copy to new location
	window.cloneDiv = function (elementSel, anchorSel, position = "after") {
		const elementObj = getObject(elementSel);
		const anchorObj = getObject(anchorSel);
		if (!elementObj || !anchorObj) return;

		const cloneObj = elementObj.cloneNode(true);

		switch (position) {
			case "before":
				anchorObj.parentNode.insertBefore(cloneObj, anchorObj);
				break;
			case "top": case "start": case "inside":
				anchorObj.insertBefore(cloneObj, anchorObj.firstChild);
				break;
			case "bottom": case "end":
				anchorObj.appendChild(cloneObj);
				break;
			case "after": default:
				anchorObj.parentNode.insertBefore(cloneObj, anchorObj.nextSibling);
				break;
		}
	};


	// Clone div and move the copies to multiple new location
	window.cloneDivs = function (wrapperSel, elementSel, anchorSel, position = "after") {
		getObjects(wrapperSel).forEach(wrapper => {
			const elementObj = getObject(elementSel, wrapper) || getObject(elementSel);  // Search within wrapper first, fall back to document

			const anchorObjs = getObjects(anchorSel, wrapper);  // Get all anchor elements within the wrapper
			if (!elementObj || !anchorObjs.length) return;

			anchorObjs.forEach(anchor => {
				const cloneObj = elementObj.cloneNode(true);

				switch (position) {
					case "before":
						anchor.parentNode.insertBefore(cloneObj, anchor);
						break;
					case "top": case "start": case "inside":
						anchor.insertBefore(cloneObj, anchor.firstChild);
						break;
					case "bottom": case "end":
						anchor.appendChild(cloneObj);
						break;
					case "after": default:
						anchor.parentNode.insertBefore(cloneObj, anchor.nextSibling);
						break;
				}
			});
		});
	};


	// Move a single div to another location
	window.moveDiv = function (elementSel, anchorSel, position = "after") {
		const elementObj = getObject(elementSel);
		const anchorObj = getObject(anchorSel);
		if (!elementObj || !anchorObj) return;

		switch (position) {
			case "before":
				anchorObj.parentNode.insertBefore(elementObj, anchorObj);
				break;
			case "top": case "start": case "inside":
				anchorObj.insertBefore(elementObj, anchorObj.firstChild);
				break;
			case "bottom": case "end":
				anchorObj.appendChild(elementObj);
				break;
			case "after": default:
				anchorObj.parentNode.insertBefore(elementObj, anchorObj.nextSibling);
				break;
		}
	};



	// Move multiple divs to another location
	window.moveDivs = function (wrapperSel, elementSel, anchorSel, position = "after") {
		getObjects(wrapperSel).forEach(wrapper => {
			const elements = getObjects(elementSel, wrapper);
			const anchors = getObjects(anchorSel, wrapper);
			if (!elements.length || !anchors.length) return;

			anchors.forEach(anchor => {
				elements.forEach(element => {
					switch (position) {
						case "before":
							anchor.parentNode.insertBefore(element, anchor);
							break;
						case "top": case "start": case "inside":
							anchor.insertBefore(element, anchor.firstChild);
							break;
						case "bottom": case "end":
							anchor.appendChild(element);
							break;
						case "after": default:
							anchor.parentNode.insertBefore(element, anchor.nextSibling);
							break;
					}
				});
			});
		});
	};

	// Add a div within an existing div
	window.addDiv = function (targetSel, newHTML = "<div></div>", position = "after") {
		const targetObjs = getObjects(targetSel);
		if (!targetObjs.length) return;

		targetObjs.forEach(target => {
			const tempElem = document.createElement('div');
			tempElem.innerHTML = newHTML;
			const newDiv = tempElem.firstChild;

			switch (position) {
				case "before":
					target.parentNode.insertBefore(newDiv, target);
					break;
				case "top": case "start":
					target.insertBefore(newDiv, target.firstChild);
					break;
				case "bottom": case "end":
					target.appendChild(newDiv);
					break;
				case "after": default:
					if (target.nextSibling) {
						target.parentNode.insertBefore(newDiv, target.nextSibling);
					} else {
						target.parentNode.appendChild(newDiv);
					}
					break;
			}
		});
	};


	// Wrap a div inside a newly formed div
	window.wrapDiv = function (targetSel, newHTML = "<div></div>", position = "outside") {
		const targetObj = getObjects(targetSel);
		if (!targetObj.length) return;

		const createWrapper = () => {
			const tempElem = document.createElement('div');
			tempElem.innerHTML = newHTML.trim();
			return tempElem.firstElementChild;
		};

		targetObj.forEach(target => {
			const wrapper = createWrapper();
			let innerWrapper = getObject('*', wrapper);
			if (!innerWrapper) { innerWrapper = wrapper; }

			if (position === "outside") {
				target.parentNode.insertBefore(wrapper, target);
				innerWrapper.appendChild(target);
			} else {
				while (target.firstChild) {
					innerWrapper.appendChild(target.firstChild);
				}
				target.appendChild(wrapper);
			}
		});
	};


	// Wrap multiple divs inside a newly formed div
	window.wrapDivs = function (targetSel, newHTML = "<div></div>") {
		const targetObj = getObjects(targetSel);
		if (!targetObj.length) return;

		const tempElem = document.createElement('template');
		tempElem.innerHTML = newHTML.trim();
		const newDiv = tempElem.content.firstChild;

		targetObj[0].parentNode.insertBefore(newDiv, targetObj[0]);

		Array.from(targetObj).forEach(target => {
			newDiv.appendChild(target);
		});
	};


	// Size a frame according to the image or video inside it
	window.sizeFrame = function (targetSel, frameSel = ".frame", scale = "0.9") {
		const targetObj = getObjects(targetSel);
		if (!targetObj.length) return;

		targetObj.forEach(target => {
			if (targetSel.includes('video')) {
				const findSize = target.parentElement,
					frame = getObject(frameSel, target),
					frameW = findSize.offsetWidth,
					frameH = findSize.offsetHeight;
				if (frame) {
					setStyles(frame, {
						'width': `${frameW}px`,
						'height': `${frameH}px`,
						'marginTop': `-${frameH}px`
					});
				}
			} else {
				const images = getObjects('img', target),
					frame = getObject(frameSel, target);
				let dimensionsSet = false;

				for (const img of images) {
					if (dimensionsSet) break;
					img.addEventListener('load', () => {
						if (dimensionsSet) return;

						const frameW = img.offsetWidth,
							frameH = img.offsetHeight;

						if (frameW > 0 && frameH > 0) {
							if (frame) {
								setStyles(frame, {
									'width': `${frameW}px`,
									'height': `${frameH}px`,
									'marginBottom': `-${frameH}px`
								});
							}
							dimensionsSet = true;
							addCSS(`${targetSel} img { transform: scale(${scale}); }`);
						}
					});
					if (img.complete) img.dispatchEvent(new Event('load'));
					if (dimensionsSet) break;
				}
			}

		});
	};


	// Turn SVG into an element's background image
	window.svgBG = function (svgSel, elementSel, position = "top") {
		const svgObj = getObject(svgSel);
		const elementObj = getObject(elementSel);
		if (!svgObj || !elementObj) return;

		const svgClone = svgObj.cloneNode(true);
		svgClone.style.position = 'absolute';

		switch (position) {
			case "bottom":
				elementObj.appendChild(svgClone);
				break;
			case "before": case "start":
				elementObj.parentNode.insertBefore(svgClone, elementObj);
				break;
			case "after": case "end":
				elementObj.parentNode.insertBefore(svgClone, elementObj.nextSibling);
				break;
			case "top": default:
				elementObj.insertBefore(svgClone, elementObj.firstChild);
				break;
		}
	};








	/*--------------------------------------------------------------
   # Set up sidebar
   --------------------------------------------------------------*/
	window.setupSidebar = function (compensate = 0, sidebarScroll = true) {

		// Shuffle array elements
		window.shuffleElements = function (nodeList) {
			let elements = Array.from(nodeList);
			for (let i = elements.length - 1; i > 0; i--) {
				const j = Math.floor(Math.random() * (i + 1));
				[elements[i], elements[j]] = [elements[j], elements[i]];           // Swap elements
			}
			return elements;
		};

		// Get elements and shuffle non-locked widgets
		const widgets = getObjects('.widget:not(.lock-to-top):not(.lock-to-bottom):not(.widget-financing):not(.widget-event)');
		const bottomWidgets = getObjects(".widget.lock-to-bottom");
		const financingWidgets = getObjects('.widget.widget-financing');
		const eventWidgets = getObjects('.widget.widget-event');

		// Get parent from whichever group has elements
		const allWidgets = [...eventWidgets, ...financingWidgets, ...widgets, ...bottomWidgets];
		const parent = allWidgets[0] ? allWidgets[0].parentNode : null;

		if (!parent) return; // Nothing to do

		// Remove elements from DOM to reinsert in new order
		widgets.forEach(widget => widget.remove());
		bottomWidgets.forEach(widget => widget.remove());
		financingWidgets.forEach(widget => widget.remove());
		eventWidgets.forEach(widget => widget.remove());

		// Append shuffled elements
		shuffleElements(eventWidgets).forEach(widget => parent.appendChild(widget));
		shuffleElements(financingWidgets).forEach(widget => parent.appendChild(widget));
		shuffleElements(widgets).forEach(widget => parent.appendChild(widget));
		bottomWidgets.forEach(widget => parent.appendChild(widget));

		['set-a', 'set-b', 'set-c'].forEach(setClass => {
			let handleSets = 0;
			const widgets = getObjects(`.widget.widget-set.${setClass}`) || [];
			widgets.forEach(widget => {
				if (handleSets > 0) widget.remove();
				handleSets++;
			});
		});

		// Desktop sidebar setup. The old mobile branch called mobileWidgets(), which was an empty
		// shell — the mobile widget order already comes from the shuffle above — so there's nothing
		// to do on mobile and we just run the desktop setup otherwise.
		if (!document.body.classList.contains('screen-mobile')) {
			desktopSidebar(compensate, sidebarScroll);
		}
	};

	/*--------------------------------------------------------------
   # Set up animation
   --------------------------------------------------------------*/
	// Set up easing
	window.convertBezier = function (easing) {
		const easingMap = {
			"easeInCubic": 'cubic-bezier(0.550, 0.055, 0.675, 0.190)',
			"easeInQuart": 'cubic-bezier(0.895, 0.030, 0.685, 0.220)',
			"easeInQuint": 'cubic-bezier(0.755, 0.050, 0.855, 0.060)',
			"easeInExpo": 'cubic-bezier(0.950, 0.050, 0.795, 0.035)',
			"easeInBack": 'cubic-bezier(0.600, -0.280, 0.735, 0.045)',
			"easeOutCubic": 'cubic-bezier(0.215, 0.610, 0.355, 1.000)',
			"easeOutQuart": 'cubic-bezier(0.165, 0.840, 0.440, 1.000)',
			"easeOutQuint": 'cubic-bezier(0.230, 1.000, 0.320, 1.000)',
			"easeOutExpo": 'cubic-bezier(0.190, 1.000, 0.220, 1.000)',
			"easeOutBack": 'cubic-bezier(0.175, 0.885, 0.320, 1.275)',
			"easeInOutCubic": 'cubic-bezier(0.645, 0.045, 0.355, 1.000)',
			"easeInOutQuart": 'cubic-bezier(0.770, 0.000, 0.175, 1.000)',
			"easeInOutQuint": 'cubic-bezier(0.860, 0.000, 0.070, 1.000)',
			"easeInOutExpo": 'cubic-bezier(1.000, 0.000, 0.000, 1.000)',
			"easeInOutBack": 'cubic-bezier(0.680, -0.550, 0.265, 1.550)'
		};
		return easingMap[easing] || easing;
	}







	// Overflow: assist in hiding overflow during animation and then making it visible again
	window.animateOverflow = function (container, delay = 2000) {
		const containerObj = getObject(container);
		if (!containerObj) return;

		containerObj.style.overflow = "hidden";
		setTimeout(() => {
			containerObj.style.overflow = "visible";
		}, delay);
	};


	// Convert waypoint offset to intersection observer offset
	window.convertOffset = function (offset) {
		if (typeof offset === 'number') return offset;

		if (typeof offset === 'string' && offset.includes('%')) {
			return Math.round(getDeviceH() * (1 - (parseInt(offset, 10) / 100)));
		}

		return parseInt(offset, 10) || 0;
	};

	// Function to create keyframes for animation
	function animationKeyframes(effect) {
		effect = effect.toLowerCase();

		let offsetTransformX = 0;
		let offsetTransformY = 0;
		let offsetScale = 1;
		let offsetRotate = 0;
		let offsetOpacity = 1;
		let offsetSkewX = 0;
		let offsetFilter = 'none', mainFilter = 'none';
		let midEffect = '';

		if (effect.includes('left')) {
			offsetTransformX = -120;
		}

		if (effect.includes('right')) {
			offsetTransformX = 120;
		}

		if (effect.includes('up')) {
			offsetTransformY = 120;
		}

		if (effect.includes('down')) {
			offsetTransformY = -120;
		}

		if (effect.includes('fade')) {
			offsetOpacity = 0;
		}

		if (effect.includes('zoom')) {
			offsetScale = 0;
		}

		if (effect.includes('drop')) {
			offsetScale = 1.4;
			offsetOpacity = 0;
		}

		if (effect.includes('blur')) {
			offsetFilter = 'blur(10px)';
			mainFilter = 'blur(0)';
		}

		if (effect.includes('roll') || effect.includes('rotate')) {
			offsetRotate = -120;
		}

		if ((effect.includes('roll') || effect.includes('rotate')) && (effect.includes('right') || effect.includes('reverse'))) {
			offsetRotate = 120;
		}

		if (effect.includes('spin')) {
			offsetRotate = -1080;
		}

		if (effect.includes('spin') && (effect.includes('right') || effect.includes('reverse'))) {
			offsetRotate = 1080;
		}

		if (effect.includes('back')) {
			offsetScale = 0.7;
			midEffect = '80% { transform: scale(0.7) translate(0, 0); }'
		}

		if (effect.includes('lightspeed')) {
			offsetSkewX = 30;
		}

		if (effect.includes('jackinthebox')) {
			offsetScale = 0;
			offsetRotate = 40;
			midEffect = `50% { transform: scale(0.75) rotate(${-offsetRotate / 2}deg); } 70% { transform: scale(0.4) rotate(${offsetRotate / 4}deg); }`;
		}

		if (effect.includes('jackinthebox') && effect.includes('reverse')) {
			offsetRotate = -40;
			midEffect = `50% { transform: scale(0.75) rotate(${-offsetRotate / 2}deg); } 70% { transform: scale(0.4) rotate(${offsetRotate / 4}deg); }`;
		}

		if (effect.includes('small')) {
			offsetTransformX = offsetTransformX * 0.07;
			offsetTransformY = offsetTransformY * 0.07;
		}

		if (effect.includes('slight')) {
			offsetTransformX = offsetTransformX * 0.02;
			offsetTransformY = offsetTransformY * 0.02;
		}

		const offsetTransform = `scale(${offsetScale}) translate(${offsetTransformX}vw, ${offsetTransformY}vh) rotate(${offsetRotate}deg) skewX(${offsetSkewX}deg)`;
		const mainTransform = 'scale(1) translate(0, 0) rotate(0deg) skewX(0)';

		let startTransform = offsetTransform;
		let endTransform = mainTransform;
		let startFilter = offsetFilter;
		let endFilter = mainFilter;
		let startOpacity = offsetOpacity;
		let endOpacity = 1;

		if (effect.includes('out')) {
			startTransform = mainTransform;
			endTransform = offsetTransform;
			startFilter = mainFilter;
			endFilter = offsetFilter;
			startOpacity = 1;
			endOpacity = offsetOpacity;
		}

		const animationName = effect;

		const keyframes = `
			 @keyframes ${animationName} {
				 0% {
					 transform:                    ${startTransform};
					 opacity  :                    ${startOpacity};
					 filter   :                    ${startFilter};
				 }

				 ${midEffect}
				 100% {
					 transform:                    ${endTransform};
					 opacity  :                    ${endOpacity};
					 filter   :                    ${endFilter};
				 }
			 }
		 `;

		const __BP_ANIMATIONS__ = window.__BP_ANIMATIONS__ || new Set();
		window.__BP_ANIMATIONS__ = __BP_ANIMATIONS__;

		if (__BP_ANIMATIONS__.has(animationName)) {
			return animationName;
		}

		__BP_ANIMATIONS__.add(animationName);

		window.__BP_ANIM_STYLE__ ??= (() => {
			const s = document.createElement('style');
			s.id = 'bp-animations';
			document.head.appendChild(s);
			return s.sheet;
		})();

		window.__BP_ANIM_STYLE__.insertRule(keyframes, window.__BP_ANIM_STYLE__.cssRules.length);

		return animationName;
	}


	// Applying styles with animation
	function applyAnimation(elementObj, speed, delay, easing, fillMode, type = 'keyframes') {
		if (type === 'keyframes') {
			setStyles(elementObj, {
				'animationDuration': `${speed}s`,
				'animationDelay': `${delay}s`,
				'animationTimingFunction': convertBezier(easing),
				'animationFillMode': `${fillMode}`
			});
		} else {
			setStyles(elementObj, {
				'transitionDuration': `${speed}s`,
				'transitionDelay': `${delay}s`,
				'transitionTimingFunction': convertBezier(easing),
			});
		}
	}


	// Handles changing classes of object during animation
	function beginAnimation(elementObj, animationName) {

		if (elementObj.classList.contains('animation-in-progress') ||
			elementObj.classList.contains('animation-complete')) {
			return;
		}

		elementObj.classList.add('animation-delayed');

		const animating = () => {
			elementObj.classList.remove('animation-queued');
			elementObj.classList.remove('animation-delayed');
			elementObj.classList.add('animation-in-progress');
			elementObj.removeEventListener('animationstart', animating);
		};

		const animated = () => {
			elementObj.classList.remove('animation-in-progress');
			elementObj.classList.add('animation-complete');
			elementObj.removeEventListener('animationend', animated);
		};

		// Add listeners
		elementObj.addEventListener('animationstart', animating);
		elementObj.addEventListener('animationend', animated);

		// Start the animation. Two things were removed here (identical visual output, less layer-tree
		// churn): (1) the hand-toggled will-change — the browser already auto-promotes an element to a
		// compositor layer for the duration of a transform/opacity animation and tears it down when it
		// ends, and the old code set will-change on animationstart, i.e. AFTER promotion already
		// happened, so it was redundant; (2) the animationName='none' → rAF → reset dance — the
		// synchronous reset immediately below overwrote the 'none' in the same tick, so it never
		// actually restarted anything (and this function only runs on not-yet-animated elements anyway).
		elementObj.style.animationName = animationName;
		elementObj.style.animationDuration = elementObj.style.animationDuration || '1s';
		elementObj.style.animationTimingFunction = elementObj.style.animationTimingFunction || 'ease';
		elementObj.style.animationFillMode = 'both';

	}


	// Scroll-triggered animation. offset follows the old Waypoints convention: the element
	// fires when its TOP reaches that point of the viewport, measured from the top
	// ("100%" = as soon as it peeks in at the bottom, "80%" = a fifth of the way up,
	// "15%" = nearly at the top).
	//
	// One shared, rAF-throttled scroll/resize check instead of an IntersectionObserver per
	// element, because IO missed three cases:
	//   - the old on-load check fired anything with a single pixel on screen, ignoring offset;
	//   - an element that jumps from below the line to above the viewport in one frame
	//     (anchor link, fast fling, scroll restore) never "intersects", so it stayed hidden;
	//   - an element near the page bottom that can never scroll up to its line never fired.
	//     Hitting the bottom of the page now fires everything still waiting.
	//
	// initDelay is no longer applied here: animateDivs/animateGrid/animateCharacters already
	// wait initDelay before calling this, so it was doubled on load and also added lag to every
	// element revealed later by scrolling. It is a page-load delay, not a per-reveal one.
	const pendingReveals = new Set();
	let revealCheckQueued = false;

	function fireReveal(item) {
		pendingReveals.delete(item);
		if (item.animationName !== false) {
			beginAnimation(item.el, item.animationName);
		} else {
			item.el.classList.remove('animation-queued');
			item.el.classList.add('animate', 'animation-complete');
		}
	}

	function checkReveals() {
		revealCheckQueued = false;
		if (!pendingReveals.size) return;
		const viewH = window.innerHeight;
		const atBottom = (window.scrollY + viewH) >= (document.documentElement.scrollHeight - 2);
		pendingReveals.forEach(item => {
			if (atBottom || item.el.getBoundingClientRect().top < viewH - item.pxOffset) fireReveal(item);
		});
	}

	function queueRevealCheck() {
		if (revealCheckQueued) return;
		revealCheckQueued = true;
		requestAnimationFrame(checkReveals);
	}

	window.addEventListener('scroll', queueRevealCheck, { passive: true });
	window.addEventListener('resize', queueRevealCheck, { passive: true });

	function observeVisibility(elementObj, offset, animationName) {
		const pxOffset = Math.max(0, convertOffset(offset));
		pendingReveals.add({ el: elementObj, pxOffset, animationName });
		queueRevealCheck();
	}

	// Animate single element
	window.animateDiv = function (elementSel, effect, delay = 0, offset = "100%", speed = 1000, easing = 'ease') {
		const elementObj = getObjects(elementSel);
		if (!elementObj.length) return;

		elementObj.forEach(element => {
			element.classList.add('animation-queued');

			const animationName = animationKeyframes(effect);
			applyAnimation(element, speed / 1000, delay / 1000, easing, 'both');
			observeVisibility(element, offset, animationName);
		});
	}


	// Animate multiple elements in a container
	window.animateDivs = function (elementSel, effect1, effect2, initDelay = 0, eachDelay = 100, offset = "100%", speed = 1000, easing = 'ease') {
		const elements = getObjects(elementSel);
		if (!elements.length) return;

		const parents = new Set();
		elements.forEach(el => el.parentElement && parents.add(el.parentElement));

		parents.forEach(parent => {
			const children = Array.from(getObjects(elementSel, parent));
			if (!children.length) return;

			let elementY = null;
			let delay = 0;

			// Queue now, not after initDelay: the head prehide (bp-anim-hide) lifts 4s after load,
			// and anything not yet .animation-queued would pop visible, then blink out to animate in.
			children.forEach(child => child.classList.add('animation-queued'));

			setTimeout(() => {
				children.forEach((child, index) => {
					const effect = (index % 2 === 0) ? effect1 : effect2;

					// Only increase delay when items are on the same row/line
					const childT = getPosition(child, 'top', parent);
					delay = (elementY === null || (childT - elementY) > 50) ? delay : (delay + eachDelay);
					elementY = childT;

					const animationName = animationKeyframes(effect);
					applyAnimation(child, speed / 1000, delay / 1000, easing, 'both');
					observeVisibility(child, offset, animationName);
				});
			}, initDelay);
		});
	};

	// Animate multiple elements in a grid
	window.animateGrid = function (elementSel, effect1, effect2, effect3, initDelay = 0, eachDelay = 100, offset = "100%", mobile = "false", speed = 1000, easing = 'ease') {
		const elementObj = getObjects(`${elementSel}:first-child`);
		if (!elementObj.length) return;

		elementObj.forEach(element => {
			element.classList.add('animation-queued');

			const containerObj = element.parentElement;
			if (!containerObj) return;

			const children = Array.from(containerObj.children);

			// Queue every column, not just the first: unqueued columns below the fold went visible
			// when the head prehide (bp-anim-hide) lifted 4s after load, then blinked out to animate in.
			children.forEach(child => child.classList.add('animation-queued'));
			const spanAllChildren = children.filter(child => child.classList.contains('span-all'));
			const otherChildren = children.filter(child => !child.classList.contains('span-all'));
			const assignFX = {
				1: [effect1],
				2: [effect2, effect3],
				3: [effect2, effect1, effect3],
				4: [effect2, effect1, effect1, effect3]
			};
			let elementY = null, delay = 0;

			setTimeout(() => {
				spanAllChildren.forEach(child => {
					const animationName = animationKeyframes(effect1);
					applyAnimation(child, speed / 1000, eachDelay / 1000, easing, 'both');
					observeVisibility(child, offset, animationName);
				});

				const num = otherChildren.length;

				otherChildren.forEach((child, index) => {
					let effect = num > 4 ? effect1 : assignFX[num][index];
					const animationName = animationKeyframes(effect);
					const childT = getPosition(child, 'top', containerObj);
					delay = elementY === null || (childT - elementY) > 50
						? delay
						: delay + eachDelay;

					elementY = childT;

					applyAnimation(child, speed / 1000, delay / 1000, easing, 'both');
					observeVisibility(child, offset, animationName);
				});
			}, initDelay);
		});
	};


	// Animate single element (using CSS in site-style.css)
	window.animateCSS = function (elementSel, delay = 0, offset = "100%", speed = 1000, easing = 'ease') {
		const elementObj = getObjects(elementSel);
		if (!elementObj.length) return;

		elementObj.forEach(element => {
			element.classList.add('animation-queued');
			applyAnimation(element, speed / 1000, delay / 1000, easing, 'both', 'transition');
			observeVisibility(element, offset, false);
		});
	};


	// Animate the hover effect of a button, and allow to finish (even if mouse out)
	window.animateBtn = function (menuSel = ".menu", notClass = "li:not(.active)", animateClass = "go-animated", inOut = 'both') {
		if (!animateClass) return;

		const menuObj = getObjects(`${menuSel} ${notClass}`);

		const addAnimationClass = (element) => {
			element.classList.add(animateClass);
			element.addEventListener('animationend', function () {
				element.classList.remove(animateClass);
			}, { once: true });
		};

		menuObj.forEach(item => {
			if (inOut === "in") {
				item.addEventListener('mouseenter', () => addAnimationClass(item));
			} else if (inOut === "out") {
				item.addEventListener('mouseleave', () => addAnimationClass(item));
			} else {
				item.addEventListener('mouseenter', () => addAnimationClass(item));
				item.addEventListener('mouseleave', () => addAnimationClass(item));
			}
		});
	};


	// Split string into characters for animation
	window.animateCharacters = function (elementSel, effect1, effect2, initDelay = 0, eachDelay = 100, offset = "100%", words = 'false') {
		let speed = 1000, easing = "easeOutQuart";
		const elementObj = getObjects(elementSel);

		elementObj.forEach(element => {
			if (element.innerHTML.includes("<")) return;
			let delay = 0;

			let contentArray = words === 'true' ? element.textContent.split(" ") : element.textContent.split("");
			let newContent = contentArray.map((item, index) => {
				if (words === 'true') {
					return `<span class="wordSplit animate">${item}</span>`;
				} else {
					return `<span class="charSplit animate">${item === " " ? "&nbsp;" : item}</span>`;
				}
			}).join(words === 'true' ? "&nbsp;" : "");

			element.innerHTML = newContent;

			const animatedElements = getObjects(".animate", element);
			setTimeout(() => {
				animatedElements.forEach((element, index) => {
					delay += eachDelay;
					const effect = index % 2 === 0 ? effect1 : effect2;
					const animationName = animationKeyframes(effect);
					applyAnimation(element, speed / 1000, delay / 1000, easing, 'both');
					observeVisibility(element, offset, animationName);
				});
			}, initDelay);
		});
	};


	/*--------------------------------------------------------------
   # Set up pages
   --------------------------------------------------------------*/
	// Remove empty & restricted elements.
	//
	// p:empty is for the stray paragraphs wpautop and the editor leave behind, which
	// are anonymous. A paragraph carrying a class, an id or hidden is a module's
	// placeholder waiting to be filled in — an error line, a running total — so those
	// stay. Removing them left the store's checkout unable to show any error at all:
	// its showError() returns early when the element is gone, so a rejected order was
	// indistinguishable from a dead button.
	getObjects('p:empty:not([class]):not([id]):not([hidden]), .archive-intro:empty, div.restricted, div.restricted + ul, li.menu-item + ul.sub-menu').forEach(el => {
		if (!el.getAttribute('role') || el.getAttribute('role') !== "status") {
			el.remove();
		}
	});

	// Remove current page from footer-menu
	getObjects('ul#footer-menu a').forEach(a => {
		if (a.getAttribute('href') === window.location.href) {
			a.removeAttribute('href');
			a.style.pointerEvents = 'none';
			a.style.opacity = '0.8';
			a.style.cursor = 'default';
			a.setAttribute('aria-disabled', 'true');
		}
	});

	// Add .page-begins to the next section under masthead for purposes of locking .top-strip
	const pageBegins = ['section', 'main'].find(selector => getObject(`#masthead + ${selector}`));

	pageBegins && getObject(`#masthead + ${pageBegins}`).classList.add('page-begins');

	// Add "noFX" class to img if it appears in any of the parent divs
	getObjects('div.noFX').forEach(div => {
		getObjects('img, a', div).forEach(elem => {
			elem.classList.add('noFX');
		});
	});

	// Add "img-widget" class to img if it appears in the sidebar
	getObjects('.widget img').forEach(img => {
		img.classList.add('img-widget');
	});

	// Set "first page" cookie
	if (!getCookie('first-page')) {
		document.body.classList.add('first-page');
		setCookie('first-page', 'set');
	} else {
		document.body.classList.add('not-first-page');
	}

	// Set "pages viewed" cookie
	let pageviews = getCookie('pages-viewed');
	if (!pageviews) {
		setCookie('pages-viewed', 1);
	} else {
		pageviews++;
		setCookie('pages-viewed', pageviews);
	}

	// Set "home-url" cookie
	if (document.body.classList.contains('alt-home')) {
		const getAltLoc = location.pathname + location.search;
		const newHome = getAltLoc.replace(/\//g, "");
		setCookie('home-url', newHome);
	}

	// Set city-specific landing page as new home page
	const homeUrl = getCookie('home-url');
	if (homeUrl) {
		const anchors = getObjects(`a[href="${window.location.origin}"], a[href="${window.location.origin}/"]`);
		anchors.forEach(anchor => {
			anchor.setAttribute("href", `${window.location.origin}/${homeUrl}`);
		});
	}

	/* 2024-05-27
	// Set Google Ads landing page as user-display-loc cookie
	   if ( typeof google_ad_location !== 'undefined' && google_ad_location != null ) {
		   setCookie('user-display-loc', google_ad_location);
	   }
   */

	// Fade in lazy loaded images removed 6/24/24 because of Kin-Tec product pics not loading
	/*
	   getObjects('img').forEach(img => img.classList.add('unloaded'));
	   getObjects('#loader img').forEach(img => img.classList.remove('unloaded'));
	   getObjects('img').forEach(img => {
		   img.addEventListener('load', function() {
			   this.classList.remove('unloaded');
		   });
		   if (img.complete) {
			   img.dispatchEvent(new Event('load'));

		   }
	   });
   */

	// Site navigation is a landmark of plain links, NOT an application menubar.
	// Label the <nav> landmark and keep native <ul>/<li>/<a> semantics. We do NOT
	// apply menubar/menuitem/none roles: role="none" on the links makes them
	// presentational, which conflicts with them being focusable (tabindex="0") and
	// carrying aria-current="page" — the exact contradiction Lighthouse flags.
	getObjects(".main-navigation, .widget-navigation").forEach(nav => {
		if ( !nav.getAttribute('aria-label') ) nav.setAttribute('aria-label', 'Main Menu');
	});

	// Handle active states and hover effects
	const manageHover = (menuSel, currents) => {
		currents.forEach(current => {
			current.classList.add("active");
			getObject('a', current).setAttribute('aria-current', 'page');
		});
		getObjects(menuSel).forEach(menuObj => {
			menuObj.addEventListener('mouseenter', () => {
				currents.forEach(c => {
					c.classList.remove("active");
					c.classList.add("dormant");
				});
				menuObj.classList.add("hover");
			});
			menuObj.addEventListener('mouseleave', () => {
				menuObj.classList.remove("hover");
				currents.forEach(c => {
					c.classList.remove("dormant");
					c.classList.add("active");
				});
			});

			menuObj.addEventListener('focusin', () => {
				currents.forEach(c => {
					c.classList.remove("active");
					c.classList.add("dormant");
				});
				menuObj.classList.add("hover");
			});

			menuObj.addEventListener('focusout', () => {
				menuObj.classList.remove("hover");
				currents.forEach(c => {
					c.classList.remove("dormant");
					c.classList.add("active");
				});
			});
		});
	};

	getObjects('h3 a[aria-hidden="true"]').forEach(a => {
		a.parentNode.setAttribute('aria-label', a.textContent);
	});

	// Give any image still missing an alt an empty one (decorative) so it passes a11y checks. A single
	// pass on `load` covers both server-rendered images and any inserted by scripts during load —
	// replacing the old dual 50 ms / 1000 ms full-document scans with one.
	window.addEventListener('load', () => {
		getObjects('img:not([alt])').forEach(img => img.setAttribute('alt', ''));
	});

	getObjects('.main-navigation ul.main-menu, .widget-navigation ul.menu').forEach(menu => {
		menu.addEventListener('focus', ev => {
			const targetElement = ev.target.closest('[aria-haspopup="true"]');
			if (targetElement) {
				targetElement.classList.add('menu-item-expanded');
				targetElement.setAttribute('aria-expanded', true);
			}
		}, true);

		menu.addEventListener('mouseenter', ev => {
			const targetElement = ev.target.closest('[aria-haspopup="true"]');
			if (targetElement) {
				targetElement.classList.add('menu-item-expanded');
				targetElement.setAttribute('aria-expanded', true);
			}
		}, true);
		menu.addEventListener('blur', ev => {
			const targetElement = ev.target.closest('[aria-haspopup="true"]');
			if (targetElement) {
				targetElement.classList.remove('menu-item-expanded');
				targetElement.setAttribute('aria-expanded', false);
			}
		}, true);
		menu.addEventListener('mouseleave', ev => {
			const targetElement = ev.target.closest('[aria-haspopup="true"]');
			if (targetElement) {
				targetElement.classList.remove('menu-item-expanded');
				targetElement.setAttribute('aria-expanded', false);
			}
		}, true);
	});

	getObjects('.main-navigation ul.main-menu a, .widget-navigation ul.menu a').forEach(a => a.setAttribute('tabindex', '0'));
	getObjects('li[aria-haspopup="true"]').forEach(li => li.setAttribute('tabindex', '-1'));

	const currents = getObjects(".main-navigation ul.main-menu > li.current-menu-item, .main-navigation ul.main-menu > li.current_page_item, .main-navigation ul.main-menu > li.current-menu-parent, .main-navigation ul.main-menu > li.current_page_parent, .main-navigation ul.main-menu > li.current-menu-ancestor, .widget-navigation ul.menu > li.current-menu-item, .widget-navigation ul.menu > li.current_page_item, .widget-navigation ul.menu > li.current-menu-parent, .widget-navigation ul.menu > li.current_page_parent, .widget-navigation ul.menu > li.current-menu-ancestor");


	const subCurrents = getObjects(".main-navigation ul.sub-menu > li.current-menu-item, .main-navigation ul.sub-menu > li.current_page_item, .main-navigation ul.sub-menu > li.current-menu-parent, .main-navigation ul.sub-menu > li.current_page_parent, .main-navigation ul.sub-menu > li.current-menu-ancestor, .widget-navigation ul.sub-menu > li.current-menu-item, .widget-navigation ul.sub-menu > li.current_page_item, .widget-navigation ul.sub-menu > li.current-menu-parent, .widget-navigation ul.sub-menu > li.current_page_parent, .widget-navigation ul.sub-menu > li.current-menu-ancestor");

	manageHover(".main-navigation ul.main-menu > li, .widget-navigation ul.menu > li", currents)
	manageHover(".main-navigation ul.sub-menu > li, .widget-navigation ul.sub-menu > li", subCurrents)


	// Animate scrolling when pressing a button with #hash as link.
	// Keep the real href intact (crawlable + valid) and just preventDefault on click —
	// don't strip it to data-target, which left skip-links / scroll-to-top with no href.
	getObjects('a[href^="#"]:not(.carousel-control-next):not(.carousel-control-prev)').forEach(link => {
		const target = link.getAttribute('href');
		link.setAttribute('data-target', target);   // retained: the one-page-nav observers below read data-target
		link.addEventListener('click', (ev) => {
			const targetObj = getObject(target);
			const compensate = Number(targetObj?.getAttribute('data-hash')) || 0;

			// if target #hash is on this page, scroll to it, otherwise link to the correct page
			if (targetObj) {
				ev.preventDefault();
				setTimeout(() => animateScroll(target, compensate), 25);
			} else {
				ev.preventDefault();
				window.location.href = "/" + target;
			}
		});
	});


	// Control Menu Buttons on "one page" site
	const menuItems = Array.from(getObjects('#desktop-navigation ul a[href^="#"], #desktop-navigation ul a[data-target^="#"]'));

	if (menuItems.length > 0) {
		const firstLink = getObject('#desktop-navigation ul a');
		if (firstLink) {
			firstLink.setAttribute('data-target', '#masthead');
			menuItems.unshift(firstLink);
		}
	}

	const scrollItems = menuItems.map(link => {
		const target = link.getAttribute('data-target') || link.getAttribute('href');
		const section = getObject(target);
		return section && window.getComputedStyle(section.parentElement).display !== 'none' ? section : null;
	}).filter(item => item !== null);

	const removeMarker = () => {
		getObjects('#desktop-navigation ul li').forEach(item => {
			item.classList.remove('current-menu-item', 'current_page_item', 'active');
		});
	}

	const observer = new IntersectionObserver(entries => {
		entries.forEach(entry => {
			if (entry.isIntersecting) {
				removeMarker();
				const activeItem = getObject(`#desktop-navigation ul a[href="#${entry.target.id}"], #desktop-navigation ul a[data-target="#${entry.target.id}"]`);
				activeItem?.parentElement.classList.add('current-menu-item', 'current_page_item', 'active');
				closeMenu();
			}
		});
	}, {
		rootMargin: `0px 0px -${convertOffset('25%')}px 0px`,
		threshold: 0.01
	});

	scrollItems.forEach(item => item && observer.observe(item));


	// If modal popup is taller than device height, make it scrollable
	getObjects('.screen-mobile .section.section-lock.position-modal .flex').forEach(element => {
		const viewportH = getDeviceH() - 100;
		if (element.offsetHeight > viewportH) {
			element.classList.add('scrollable');
		}
	});


	// Handle locked sections and close button
	window.addEventListener('load', () => {
		const sections = getObjects('section.section-lock');

		// Visitor stats (computed once per page load) for visitor/visits targeting.
		// bpReturning: visited the site in a PRIOR session. bpVisits: lifetime pageview count.
		let bpReturning = false, bpVisits = 1;
		try {
			const seen = localStorage.getItem('bp_seen');
			const sess = sessionStorage.getItem('bp_returning');
			if (sess === null) {
				bpReturning = !!seen; // known visitor starting a fresh session
				sessionStorage.setItem('bp_returning', bpReturning ? '1' : '0');
				if (!seen) localStorage.setItem('bp_seen', Date.now().toString());
			} else {
				bpReturning = sess === '1';
			}
			bpVisits = (parseInt(localStorage.getItem('bp_pageviews') || '0', 10) || 0) + 1;
			localStorage.setItem('bp_pageviews', String(bpVisits));
		} catch (e) {}

		// Open a popup. screen_lock="false" leaves the page scrollable and clickable behind it.
		const openLock = section => {
			section.classList.add("on-screen");
			if (section.dataset.screenLock !== "false") {
				document.body.classList.add('locked');
				// A header popup sits in the page flow, so a visitor who has scrolled down
				// would get a frozen page with the message out of sight above them.
				if (section.dataset.pos === "header") window.scrollTo({ top: 0, behavior: 'instant' });
			}
			section.focus();
		};

		sections.forEach(section => {
			const sectionID = section.id;
			const initDelay = section.dataset.delay;
			const lockPos = section.dataset.pos;
			const buttonActivated = section.dataset.btn;
			let cookieExpire = section.dataset.show;
			cookieExpire = cookieExpire === "always" ? 0.000001 : cookieExpire === "never" ? 100000 : cookieExpire === "session" ? null : cookieExpire;

			const closeButton = getObject('.closeBtn', section);
			moveDiv(closeButton, closeButton.nextElementSibling, 'top');
			keyPress(closeButton);
			closeButton.addEventListener('click', () => handleButtonClose(section, sectionID, cookieExpire));

			if (lockPos === "top") {
				section.style.top = `${mobileMenuBarH()}px`;
			} else if (lockPos === "bottom") {
				section.style.bottom = "0";
			} else if (lockPos === "header") {
				section.style.display = "grid";
			}

			if (buttonActivated === "yes") {
				const modal = getObject('.modal-btn');
				if (modal) {
					modal.addEventListener('click', () => openLock(section));
				}
			}

			if (buttonActivated === "no" && getCookie("display-" + sectionID) !== "no") {
				const device = section.dataset.device || "all";
				const isMobile = !!document.querySelector('.screen-mobile');
				const visitor = section.dataset.visitor || "all";
				const minVisits = parseInt(section.dataset.visits, 10);

				const eligible =
					!(device === "desktop" && isMobile) && !(device === "mobile" && !isMobile) &&
					!(visitor === "new" && bpReturning) && !(visitor === "returning" && !bpReturning) &&
					!(!isNaN(minVisits) && minVisits > 0 && bpVisits < minVisits);

				if (eligible) {
					let shown = false;
					let timer = null;
					let idleTimer = null;
					const idleEvents = ['mousemove', 'keydown', 'scroll', 'touchstart', 'click'];
					const resetIdle = () => {
						clearTimeout(idleTimer);
						idleTimer = setTimeout(show, (parseInt(section.dataset.idle, 10) || 0) * 1000);
					};
					const cleanup = () => {
						document.removeEventListener("mouseleave", onExit);
						window.removeEventListener("scroll", onScroll);
						if (timer) clearTimeout(timer);
						if (idleTimer) clearTimeout(idleTimer);
						idleEvents.forEach(ev => window.removeEventListener(ev, resetIdle));
					};
					const show = () => {
						if (shown) return;
						shown = true;
						cleanup();
						openLock(section);
					};

					// Timed trigger — set delay="none" (or 0) to disable, e.g. for exit-only popups.
					const delayMs = parseInt(initDelay, 10);
					if (!isNaN(delayMs) && delayMs > 0) timer = setTimeout(show, delayMs);

					// Exit-intent trigger (desktop only — there's no cursor on mobile). Armed after a
					// short grace period so it can't fire the instant the page loads.
					const onExit = (e) => { if (e.clientY <= 0) show(); };
					if (section.dataset.exit === "yes" && !isMobile) {
						setTimeout(() => { if (!shown) document.addEventListener("mouseleave", onExit); }, 2000);
					}

					// Scroll-depth trigger — fires once the visitor scrolls past N% of the page.
					const scrollPct = parseInt(section.dataset.scroll, 10);
					const onScroll = () => {
						const h = document.documentElement.scrollHeight - window.innerHeight;
						const pct = h > 0 ? (window.scrollY / h) * 100 : 0;
						if (pct >= scrollPct) show();
					};
					if (!isNaN(scrollPct) && scrollPct > 0) window.addEventListener("scroll", onScroll, { passive: true });

					// Idle trigger — show after N seconds of no activity (resets on any interaction).
					const idleSec = parseInt(section.dataset.idle, 10);
					if (!isNaN(idleSec) && idleSec > 0) {
						idleEvents.forEach(ev => window.addEventListener(ev, resetIdle, { passive: true }));
						resetIdle();
					}
				}
			}

			section.addEventListener('click', () => {
				setCookie("display-" + sectionID, "no", cookieExpire);
				getObjects('video').forEach(video => {
					video.pause();
					video.currentTime = 0;
				});
				// Guarded: stopAllVideos lives in script-video.js now, which is only
				// enqueued on pages that actually rendered a [vid] or [yt-channel]. A
				// modal on a page with no video would otherwise throw on close.
				if (typeof stopAllVideos === 'function') stopAllVideos();
			});
		});

	});

	function handleButtonClose(section, sectionID, cookieExpire) {
		section.classList.remove("on-screen");
		// Stay locked if another popup that locks the screen is still open.
		document.body.classList.toggle('locked', !!getObject('.section-lock.on-screen:not([data-screen-lock="false"])'));
		setCookie("display-" + sectionID, "no", cookieExpire);
		if (section.dataset.pos === "header") {
			section.style.cssText = "max-height:0; padding-top:0; padding-bottom:0; margin-top:0; margin-bottom:0;";
		}
	}



	// Set up mobile menu animation.
	// Parent items keep their real href (crawlable); the first tap is intercepted with
	// preventDefault (below) to open the submenu instead of navigating. A grouping parent
	// with no URL of its own inherits its first child's link so it still points somewhere.
	getObjects('#mobile-navigation li.menu-item-has-children > a').forEach(link => {
		if ( !link.getAttribute('href') ) {
			const firstChild = getObject('ul.sub-menu a[href]', link.parentElement);
			if (firstChild) link.setAttribute('href', firstChild.getAttribute('href'));
		}
	});

	const activateBtn = getObject("#mobile-menu-bar .activate-btn");
	const topPush = document.body.classList.contains("top-push");
	const mobileMenu = getObject('#mobile-navigation');
	const subMenu = getObjects('ul.sub-menu', mobileMenu);

	window.closeMenu = function () {
		document.body.classList.remove("mm-active");

		//if (mobileMenu.offsetParent !== null && activateBtn) {  // mobileMenu.offsetParent !== null should determine whether the menu is visible or not (i.e. mobile device)
		if (activateBtn) {
			activateBtn.classList.remove("active");
		}

		//if (mobileMenu.offsetParent !== null && topPush) {
		if (topPush) {
			const tpPage = getObject(".top-push.screen-mobile #page");
			if (tpPage) tpPage.style.top = "0";
			let ckStuck = getObject(".top-push.screen-mobile .top-strip.stuck");
			if (ckStuck !== null) {
				ckStuck.style.top = `${mobileMenuBarH()}px`;
			}
		}
	};

	window.openMenu = function () {
		document.body.classList.add("mm-active");

		if (activateBtn) {
			activateBtn.classList.add("active");
		}

		if (mobileMenu.offsetParent !== null && topPush) {
			const getMenuH = getObject("#mobile-navigation").offsetHeight;
			const getTotalH = getMenuH + mobileMenuBarH();
			getObject(".top-push.screen-mobile.mm-active #page").style.top = `${getMenuH}px`;
			let ckStuck = getObject(".top-push.screen-mobile.mm-active .top-strip.stuck");
			if (ckStuck !== null) {
				ckStuck.style.top = `${getTotalH}px`;
			}

		}
	};

	window.closeSubMenu = function (subMenu) {
		subMenu.classList.remove("active");
		subMenu.style.height = "0";
	};

	window.openSubMenu = function (subMenu, subH) {
		if (NodeList.prototype.isPrototypeOf(subMenu) || Array.isArray(subMenu)) {
			subMenu.forEach(sub => {
				sub.classList.remove("active");
				sub.style.height = "0";
			});
		} else {
			subMenu.classList.remove("active");
			subMenu.style.height = "0";
		}

		subMenu.classList.add("active");
		// Measure the height live (scrollHeight = full content height even while collapsed) so the
		// open height is always correct. The passed subH is cached at page load — before a
		// swap-loaded heading font finishes — so it can be a few px short and clip the last item.
		subMenu.style.height = `${subMenu.scrollHeight || subH}px`;
	};

	if (activateBtn) {
		activateBtn.addEventListener('click', function () {
			if (this.classList.contains("active")) {
				closeMenu();
			} else {
				openMenu();
			}
		});
	}

	if (subMenu) {
		const subHeights = subMenu.map(sub => sub.offsetHeight); // all reads first
		subMenu.forEach((sub, i) => {
			closeSubMenu(sub); // writes
			// First tap on a closed parent opens its submenu instead of navigating;
			// once open, a second tap follows the (still-present) real href.
			const parentLink = sub.previousElementSibling;
			if (parentLink) parentLink.addEventListener('click', (ev) => {
				if (!sub.classList.contains("active")) ev.preventDefault();
			});
			sub.parentElement.addEventListener('click', () => {
				if (!sub.classList.contains("active")) {
					openSubMenu(sub, subHeights[i]);
				} else {
					closeSubMenu(sub);
				}
			});
		});
	}

	getObjects('#mobile-navigation li:not(.menu-item-has-children)').forEach(item => {
		item.addEventListener('click', () => {
			closeMenu();
		});
	});


	// Determine which day of week and add active class on office-hours widget
	const todayIs = new Date().getDay();
	const days = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
	const dayClass = `row-${days[todayIs]}`;

	getObjects('.office-hours').forEach(officeHours => {
		const dayElement = getObject(`.${dayClass}`, officeHours);
		if (dayElement) {
			dayElement.classList.add("today");
		}
	});


	// The video facades and stopAllVideos() moved to script-video.js, which [vid]
	// and [yt-channel] enqueue on demand — no reason to ship that to every page on
	// the site when most carry no video at all. Anything here that calls
	// stopAllVideos() has to tolerate its absence; see the section-lock handler.


	// Add 'alt' class to sections to trigger the alternate input & button styles
	window.addAltStyle = function (sections, style = 'style-alt') {
		getObjects(sections).forEach(section => {
			section.classList.add(style);
		});
	};


	// Switch classes for sections
	window.switchAltStyle = function (sections, remove = 'old-style', add = 'new-style') {
		getObjects(sections).forEach(section => {
			section.classList.remove(remove);
			section.classList.add(add);
		});
	};


	// Get link from a href and attach to the li (for use with Menu BG)
	getObjects('#desktop-navigation ul.main-menu > li:not(.menu-item-has-children), #desktop-navigation ul.sub-menu > li').forEach(item => {
		item.addEventListener('click', function () {

			const link = getObject('a', this).getAttribute('href');
			if (link) {
				window.location.href = link;
			}
		});
	});


	// Move ad promo on blog pages
	const adObj = getObject('.place-ad');
	if (adObj) {
		const postObj = getObjects('.single-post .entry-content *');
		let posP = Math.ceil(postObj.length / 2);
		if (postObj.length > 30) { posP = 10; }

		const insertObj = getObject('div.insert-promo');
		if (insertObj) {
			moveDiv(adObj, insertObj, 'before');
			insertObj.remove();
		} else {
			const h2Obj = getObjects('.single-post .entry-content h2');
			if (h2Obj.length > 1) {
				moveDiv(adObj, h2Obj[1], 'before');
			} else if (h2Obj.length === 1) {
				moveDiv(adObj, h2Obj[0], 'before');
			} else {
				const targetObj = getObject('.single-post .entry-content *:nth-child(' + posP + ')');
				if (targetObj) {
					moveDiv(adObj, targetObj, 'after');
				}
			}
		}
	}


	// Blog Archive page - tag list drop-down functionality
	var tagDropdown = getObject('#tag-dropdown');
	if (tagDropdown) {
		tagDropdown.addEventListener('change', function () {
			var tagLink = this.value;
			if (tagLink) {
				window.location.href = tagLink;
			}
		});
	}


	// Apply border-radius from img.testimonial to anonymous svg
	var imgTestimonial = getObject('.img-testimonials');
	if (imgTestimonial) {
		var style = window.getComputedStyle(imgTestimonial);
		var iconRadius = style.getPropertyValue('border-radius');
		var iconBorder = style.getPropertyValue('border');

		getObjects('.anonymous-icon').forEach(icon => {
			icon.style.borderRadius = iconRadius;
			icon.style.border = iconBorder;
		});
	}


	// Menu-clip: strip starts clipped to its own box (contains the intro
	// animation); after 2.5s expand the clip so hover drop-downs can overflow
	const menuClip = getObject('.menu-clip .menu-strip');
	if (menuClip) {
		setTimeout(() => menuClip.classList.add('menu-revealed'), 2500);
	}


	// Areas We Serve - Expandable List Items
	const list = getObject(".areas-we-serve");

	if (list) {
		list.addEventListener("click", e => {
			const li = e.target.closest("li");
			if (!li || e.target.tagName.toLowerCase() === "a") return;

			getObjects(".areas-we-serve > li").forEach(item =>
				item.classList.remove("open")
			);

			li.classList.add("open");
		});
	}

	/*--------------------------------------------------------------
 # Screen resize
 --------------------------------------------------------------*/
	window.screenResize = function () {
		const thisDeviceW = getDeviceW();
		// Batch reads before any writes
		const page = getObject('#page');
		const wrap = getObject('#wrapper-content');
		const pageH = page ? page.offsetHeight : 0;

		document.body.classList.remove('screen-5', 'screen-4', 'screen-3', 'screen-2', 'screen-1', 'screen-mobile', 'screen-desktop');

		thisDeviceW > 1280 ? document.body.classList.add("screen-5", "screen-desktop") :
			thisDeviceW > mobileCutoff ? document.body.classList.add("screen-4", "screen-desktop") :
				thisDeviceW > 860 ? document.body.classList.add("screen-3", "screen-mobile") :
					thisDeviceW > 576 ? document.body.classList.add("screen-2", "screen-mobile") :
						document.body.classList.add("screen-1", "screen-mobile");


		// Resize video on mobile, if necessary
		if (thisDeviceW <= 860) {
			getObjects('.block-video video[data-mobile-w]').forEach(video => {
				const mobileW = parseFloat(video.getAttribute('data-mobile-w'));
				video.style.width = `${mobileW}%`;
				video.style.left = `${-(mobileW - 100) / 2}%`;
			});
		} else {
			getObjects('.block-video video[data-mobile-w]').forEach(video => {
				video.style.width = '100%';
				video.style.left = '0%';
			});
		}


		// Close any open menus on mobile (when device ratio changes)
		const menuSearch = getObject('#mobile-navigation > #mobile-menu .menu-search-box input[type="search"]');
		if (!menuSearch || !menuSearch.matches(':focus')) {
			closeMenu();
		}


		// Shift #secondary to bottom of mobile site
		const sidebar = getObject('#secondary');
		if (sidebar) {
			if (document.body.classList.contains("screen-mobile")) {
				moveDiv(sidebar, '#colophon', 'before');
			} else {
				moveDiv(sidebar, '#primary', 'after');
			}
		}


		// Ensure "-faux" elements remain correct size
		// Batch reads first
		const fauxUpdates = [];
		getObjects('div[class*="-faux"]').forEach(fauxDiv => {
			let fauxClass = `.${fauxDiv.className.replace(/\s+/g, '.')}`;
			let mainClass = fauxClass.replace("-faux", "");
			let mainElement = getObject(mainClass);

			if (!mainElement) {
				let mainID = `#${fauxDiv.className.replace(/\s+/g, '#')}`;
				mainClass = mainID.replace("-faux", "");
				mainElement = getObject(mainClass);
			}

			if (mainElement && window.getComputedStyle(mainElement).display !== 'none') {
				const h = mainElement.offsetHeight; // read
				fauxUpdates.push({ selector: fauxClass, height: h });
			} else {
				fauxUpdates.push({ selector: fauxClass, height: 0 });
			}
		});

		const badge = getObject('.wp-google-badge');
		const badgeH = badge && window.getComputedStyle(badge).display !== 'none'
			? badge.offsetHeight
			: 0;

		// Then batch writes
		fauxUpdates.forEach(({ selector, height }) => {
			getObjects(selector).forEach(el => el.style.height = `${height}px`);
		});
		getObjects('.wp-google-badge-faux').forEach(el => el.style.height = `${badgeH}px`);


		if (page && wrap) {
			if (getDeviceH() > pageH) {
				wrap.classList.add("extended");
			} else {
				wrap.classList.remove("extended");
			}
		}

		// Handle multiple Google review locations on mobile
		if (getDeviceW() > mobileCutoff) {
			getObjects('.wp-google-badge .wp-google-badge-btn').forEach(btn => btn.style.display = 'block');

		} else {
			const buttons = getObjects('.wp-google-badge .wp-google-badge-btn');
			if (buttons.length > 1) {
				buttons.forEach(btn => btn.style.display = 'none');
				const rand = Math.floor(Math.random() * buttons.length);
				buttons[rand].style.display = 'block';
			}
		}

		// Position side-by-side images that have borders, outlines, etc.
		getObjects('ul.side-by-side').forEach(ul => {
			let images = getObjects('img', ul);
			let totalWidth = 0;

			images.forEach(img => {
				const cssFilter = getComputedStyle(img).filter;
				const dropShadowComponents = cssFilter.split("drop-shadow(").slice(1);
				dropShadowComponents.forEach(component => {
					const parts = component.split(" ");
					let chk_first = parseFloat(parts[3].replace(/[)-]|px/g, ''));
					let chk_second = parseFloat(parts[4].replace(/[)-]|px/g, ''));

					totalWidth += (chk_first < 1 && chk_first > 0) ? chk_second : chk_first;
				});

				totalWidth += parseInt(getComputedStyle(img).borderLeftWidth) + parseInt(getComputedStyle(img).borderRightWidth) + parseInt(getComputedStyle(img).outlineWidth);
			});

			ul.style.padding = `${totalWidth}px`;
			ul.style.marginLeft = `-${totalWidth / 2}px`;
		});

		// When using parallax in #wrapper-top, slide the .message below the image on mobile
		const message = getObject('#wrapper-top .message');
		if (message && thisDeviceW < mobileCutoff) {
			// .section-parallax, not the retired .section-parallax-disabled: that class only ever existed
			// on the is_mobile() branch, so once a desktop-warmed cache entry was served to a phone this
			// selector matched nothing and the message silently stopped moving.
			moveDiv(message, '#wrapper-top .section-parallax', 'after');
		}

		// Hero background parallax: animate object-position on the responsive <img class="hero-bg">.
		// rAF-throttled + passive; the img sits on its own layer (.hero-bg { transform: translateZ(0) })
		// so the drift repaint stays isolated. Once.
		//
		// top-y / bottom-y are measured in SCREEN PIXELS of the pan, not as a fraction of img-h. The
		// original math divided by img-h because the backdrop was a CSS background painted at
		// `background-size: {img-w}px {img-h}px` — its natural size — so the pan distance was
		// `boxH - img-h`, a constant at every viewport width, and a fraction of img-h was a stable
		// number of pixels. This <img> is object-fit:cover, so it is scaled to the BOX: the pan is
		// `coverH - boxH` where `coverH = boxW x img-h/img-w`, which grows with the window. Kept as a
		// fraction of img-h, the same top-y meant ~3x less travel at 1600px than the author tuned, and
		// NOTHING at all below ~1275px — where the box is taller than the cover-fitted image, cover
		// switches to height-driven scaling, the pan is exactly 0 and both attributes are no-ops.
		//
		// So the fraction is taken against the real pan instead: top-y trims N px off the start of the
		// travel, bottom-y trims N px off the end, identical at every width. Defaults (0/0) are an
		// unchanged full 100%->0% sweep. The result is clamped into the box because a background could
		// tile past its own edge (background-repeat defaulted to repeat) and an <img> cannot — an
		// overshooting value used to be papered over and would now be a bare transparent gap.
		if ( !window.__bpHeroDriftInit ) {
			window.__bpHeroDriftInit = true;
			const heroLayers = getObjects('.hero-bg');
			const reduceMotion = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
			if ( heroLayers.length && !reduceMotion ) {
				let heroTicking = false;
				const driftHeroes = () => {
					// Parallax stays off at mobile widths, as it always was under the old is_mobile() branch —
					// but by viewport now, so one cached page behaves correctly on every device. Bailing here
					// also leaves object-position to style-grid.css, which is what applies --hero-x-m: the
					// mobile focal point has ONE implementation, not a CSS rule racing a JS writer.
					// Clearing the inline value matters on a resize across the breakpoint: whatever the drift
					// last wrote would otherwise outrank the stylesheet and pin the desktop X on a phone width.
					if ( getDeviceW() <= mobileCutoff ) {
						heroLayers.forEach(img => img.style.removeProperty('object-position'));
						return;
					}
					const deviceH = window.innerHeight;
					heroLayers.forEach(img => {
						// closest(), not parentElement: an art-directed hero wraps this <img> in a
						// <picture>, so parentElement would be that wrapper and every read below
						// (rect, imgHeight, posX) would come back empty.
						const sec = img.closest('.hero-box');
						if (!sec) return;
						const obj = sec.getBoundingClientRect();
						if (obj.bottom < 0 || obj.top > deviceH) return;             // off-screen: skip
						const objTop = obj.top, objHeight = obj.height;
						const posX   = sec.dataset.posX || '50%';

						// How far the cover-fitted image can actually move inside its box. naturalWidth/
						// naturalHeight describe the file the browser really chose (which for an
						// art-directed <picture> hero is NOT the one img-w/img-h describe), and fall back
						// to the authored attributes only while the image is still undecoded.
						const boxW = img.clientWidth, boxH = img.clientHeight;
						const natW = img.naturalWidth  || parseFloat(img.getAttribute('width'))  || 0;
						const natH = img.naturalHeight || parseFloat(img.getAttribute('height'))
						             || parseFloat(sec.dataset.imgHeight) || 0;
						if (!natW || !natH || !boxW || !boxH) return;
						const travel = Math.max(0, (boxW * natH / natW) - boxH);
						// Box is taller than the cover fit: there is no slack to pan. REMOVE the inline value
						// rather than just bailing — a wider window may have written one, and left behind it
						// outranks style-grid.css and pins a stale focal point for the rest of the session.
						if (!travel) { img.style.removeProperty('object-position'); return; }

						const startScroll = objTop - deviceH;
						const endScroll   = objTop + objHeight;
						const scrollRange = endScroll - startScroll;
						let objScroll = Math.max(0, Math.min(endScroll / scrollRange, 1));
						objScroll = 1 - objScroll;

						// Shift = how far the image is pushed UP inside the box, in px. It sweeps from the
						// fully-raised end of the pan (minus top-y) to the fully-lowered one (plus bottom-y).
						const startShift = travel - (parseFloat(sec.dataset.topY)    || 0);
						const endShift   =          (parseFloat(sec.dataset.bottomY) || 0);
						let shift = startShift + ((endShift - startShift) * objScroll);
						shift = Math.max(0, Math.min(shift, travel));

						// object-position Y% resolves to (boxH - coverH) * Y/100 = -travel * Y/100.
						const finalPosY = (shift / travel) * 100;
						img.style.objectPosition = `${posX} ${finalPosY.toFixed(2)}%`;
					});
					heroTicking = false;
				};
				const onScrollResize = () => { if (!heroTicking) { heroTicking = true; requestAnimationFrame(driftHeroes); } };
				window.addEventListener('scroll', onScrollResize, { passive: true });
				window.addEventListener('resize', onScrollResize, { passive: true });
				// The pan distance is derived from the image's NATURAL size, which is 0 until it decodes —
				// so a hero that is still loading bails out of driftHeroes() and, with no scroll yet, would
				// sit at its CSS default until the visitor moved. Re-run as each one lands.
				heroLayers.forEach(img => { if (!img.complete) img.addEventListener('load', onScrollResize, { once: true }); });
				driftHeroes();
			}
		}
	};

	// 9/11/25 - Father Son Home Watch - changed height to auto, minHeight to height of background.  This keeps it from cutting off content if it exists, but still keeps the background visible if no content exists

	/*--------------------------------------------------------------
   # ADA compliance
   --------------------------------------------------------------*/
	// Update ids for labels & inputs in #request-quote-modal for ADA compliance
	getObjects('#request-quote-modal div.form-input').forEach(formInput => {
		const label = getObject('label', formInput);
		const input = getObject('input', formInput);
		const textarea = getObject('textarea', formInput);
		const select = getObject('select', formInput);

		const updateId = (element, baseId) => {
			if (element) {
				element.id = 'modal-' + baseId;
			}
		};

		if (input) {
			updateId(input, input.id);
			if (label) { label.setAttribute('for', input.id); }
		} else if (textarea) {
			updateId(textarea, textarea.id);
			if (label) { label.setAttribute('for', textarea.id); }
		} else if (select) {
			updateId(select, select.id);
			if (label) { label.setAttribute('for', select.id); }
		}
	});

});