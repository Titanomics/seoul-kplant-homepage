/*
 * 홈 팝업(kplant-core Popups — 2026-11-27). 외부 요청 0, 쿠키 0.
 * - 서버가 hidden 으로 넣은 창 중 기간 안(data-start ≤ 오늘 ≤ data-end, 서울 날짜 — 페이지 캐시가 있어도 끝일 뒤에는 숨김)이고
 *   "오늘 하루 보지 않기"를 누르지 않은 창만 보인다.
 * - "오늘 하루 보지 않기" = 이 기기 localStorage 에 'kplant-popup-hide:{번호}' → 서울 날짜 'YYYY-MM-DD' 만 저장(개인정보 아님, 서버로 가지 않음).
 *   다른 날 값은 읽을 때 지운다. 저장이 막힌 브라우저(사생활 보호 등)에서는 이번 화면만 닫힌다.
 * - 비모달 대화상자: 열리면 첫 창으로 초점, Esc = 초점이 있는 창(없으면 맨 앞 창) 닫기, Tab 은 창 안 단추 순서대로 이어 페이지로.
 *   1280px 미만(태블릿·휴대폰)은 한 번에 하나(.is-current — popup.css) — 닫으면 다음 창으로 초점이 간다. 넓은 PC 는 나란히.
 */
(function () {
	'use strict';

	var root = document.querySelector('[data-kplant-popups]');
	if (!root) {
		return;
	}
	var PREFIX = 'kplant-popup-hide:';

	/** 서울 날짜 'YYYY-MM-DD'(한국은 서머타임 없음 — UTC+9). */
	function today() {
		return new Date(Date.now() + 9 * 3600 * 1000).toISOString().slice(0, 10);
	}

	function stored(id) {
		try {
			return window.localStorage.getItem(PREFIX + id);
		} catch (e) {
			return null;
		}
	}

	function store(id, value) {
		try {
			if (value === null) {
				window.localStorage.removeItem(PREFIX + id);
			} else {
				window.localStorage.setItem(PREFIX + id, value);
			}
		} catch (e) {
			// 저장이 막힌 브라우저 — 이번 화면만 닫는다.
		}
	}

	var day = today();
	var open = [];
	Array.prototype.forEach.call(root.querySelectorAll('[data-kplant-popup]'), function (el) {
		var id = el.getAttribute('data-kplant-popup');
		var start = el.getAttribute('data-start') || '';
		var end = el.getAttribute('data-end') || '';
		var hidden = stored(id);
		if (hidden !== null && hidden !== day) {
			store(id, null);
			hidden = null;
		}
		if ((start !== '' && day < start) || end === '' || day > end || hidden === day) {
			el.parentNode.removeChild(el);
			return;
		}
		open.push(el);
	});
	if (open.length === 0) {
		return;
	}

	var before = document.activeElement;

	function focusPopup(el) {
		try {
			el.focus({ preventScroll: true });
		} catch (e) {
			el.focus();
		}
	}

	function current() {
		return open.length ? open[0] : null;
	}

	function close(el, forToday) {
		var index = open.indexOf(el);
		if (index < 0) {
			return;
		}
		var hadFocus = el.contains(document.activeElement);
		if (forToday) {
			store(el.getAttribute('data-kplant-popup'), day);
		}
		open.splice(index, 1);
		el.parentNode.removeChild(el);
		var next = current();
		if (next) {
			next.classList.add('is-current');
			if (hadFocus) {
				focusPopup(next);
			}
			return;
		}
		root.hidden = true;
		if (!hadFocus) {
			return;
		}
		if (before && before !== document.body && document.contains(before) && typeof before.focus === 'function') {
			before.focus();
			return;
		}
		// 처음에 초점이 없었으면 문서 맨 앞에서 다시 Tab 이 시작되게.
		var body = document.body;
		var had = body.hasAttribute('tabindex');
		if (!had) {
			body.setAttribute('tabindex', '-1');
		}
		focusPopup(body);
		if (!had) {
			body.removeAttribute('tabindex');
		}
	}

	root.addEventListener('click', function (event) {
		var button = event.target && event.target.closest ? event.target.closest('[data-kplant-popup-close],[data-kplant-popup-today]') : null;
		if (!button) {
			return;
		}
		var el = button.closest('[data-kplant-popup]');
		if (el) {
			close(el, button.hasAttribute('data-kplant-popup-today'));
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key !== 'Escape' || event.defaultPrevented || root.hidden) {
			return;
		}
		// 메뉴 드로어가 열려 있으면(테마가 뒤쪽 — 이 묶음 포함 — 을 inert 로 묶는다) Esc 는 드로어 몫이다(Neon P2).
		if (root.inert || (root.closest && root.closest('[inert]')) || document.querySelector('.kplant-drawer[open]')) {
			return;
		}
		var active = document.activeElement;
		var el = active && active.closest ? active.closest('[data-kplant-popup]') : null;
		if (!el) {
			// 다른 곳(메뉴 드로어·언어 목록 등)에 초점이 있으면 그쪽 Esc 를 가로채지 않는다.
			if (active && active !== document.body && active !== document.documentElement) {
				return;
			}
			el = current();
		}
		if (el && root.contains(el)) {
			event.preventDefault();
			close(el, false);
		}
	});

	open[0].classList.add('is-current');
	root.hidden = false;
	focusPopup(open[0]);
})();
