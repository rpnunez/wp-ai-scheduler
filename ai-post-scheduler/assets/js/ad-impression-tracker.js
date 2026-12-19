/**
 * Ad impression beacon (frontend, loaded only on posts that contain an ad slot).
 *
 * Reports an impression when an ad slot is at least half visible. Each ad set
 * is reported once per page view. No cookies are set and nothing identifying
 * the visitor is sent.
 *
 * @package AI_Post_Scheduler
 * @since 3.9.1
 */
(function() {
	'use strict';

	var config = window.aipsAdImpressions || {};
	if (!config.endpoint || !config.postId || !window.URLSearchParams || !('IntersectionObserver' in window)) {
		return;
	}

	var sent = {};

	function send(adSetId) {
		if (sent[adSetId]) {
			return;
		}
		sent[adSetId] = true;

		var body = new URLSearchParams({ ad_set_id: adSetId, post_id: config.postId });
		if (navigator.sendBeacon && navigator.sendBeacon(config.endpoint, body)) {
			return;
		}
		if (window.fetch) {
			window.fetch(config.endpoint, { method: 'POST', body: body, keepalive: true, credentials: 'omit' });
		}
	}

	var observer = new IntersectionObserver(function(entries) {
		entries.forEach(function(entry) {
			if (!entry.isIntersecting) {
				return;
			}
			observer.unobserve(entry.target);
			send(entry.target.getAttribute('data-ad-set-id'));
		});
	}, { threshold: 0.5 });

	document.querySelectorAll('.aips-ad-slot[data-ad-set-id]').forEach(function(slot) {
		observer.observe(slot);
	});
})();
