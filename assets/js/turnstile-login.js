/* Turnstile on the login forms (inc/theme-settings/security/login.php).
 *
 * A password manager fills the form and submits it before Turnstile has its token, which takes a second or two. Such a
 * submit is held until the token arrives, then sent again. If Turnstile wants its box ticked, it waits for that. If nothing
 * comes (Cloudflare down or blocked), the form is sent anyway after 10 seconds and the server decides.
 */
(function () {
	var asksForAClick = false;
	window.devbaseTurnstileInteractive = function () { asksForAClick = true; };

	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form.querySelector || !form.querySelector('.devbase-login-captcha .cf-turnstile')) { return; }

		function token() {
			var input = form.querySelector('[name="cf-turnstile-response"]');
			return input ? input.value : '';
		}

		if (token() || form.devbaseGaveUp) { return; }

		event.preventDefault();
		event.stopImmediatePropagation();
		if (form.devbaseWaiting) { return; }

		form.devbaseWaiting = true;
		var submitter = event.submitter;
		var started = Date.now();
		var timer = window.setInterval(function () {
			var late = !asksForAClick && Date.now() - started > 10000;
			if (!token() && !late) { return; }

			window.clearInterval(timer);
			form.devbaseWaiting = false;
			form.devbaseGaveUp = !token();
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit(submitter || undefined);
			} else {
				form.submit();
			}
		}, 200);
	}, true);
}());
