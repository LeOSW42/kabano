// Animation du header au défilement.
(function ($) {
	"use strict";

	var compact = null;
	var animationDuration = 100;

	function animateHeader(isCompact) {
		var $header = $("header.site-header");
		var $content = $header.find("#Hcontent");
		var $logo = $header.find("#logo");
		var $logoImage = $logo.find("img");
		var $navLinks = $header.find(".nav-link");

		// Évite les animations qui s'empilent lors d'un scroll rapide.
		$header.stop(true, false);
		$content.stop(true, false);
		$logo.stop(true, false);
		$logoImage.stop(true, false);
		$navLinks.stop(true, false);

		if (isCompact) {
			$header.animate({ height: "45px" }, animationDuration);
			$content.animate({ height: "45px" }, animationDuration);
			$logoImage.animate({ height: "34px" }, animationDuration);
			$logo.animate({ paddingTop: "3px" }, animationDuration);
			$navLinks.animate({ minHeight: "45px" }, animationDuration);
		} else {
			$header.animate({ height: "65px" }, animationDuration);
			$content.animate({ height: "65px" }, animationDuration);
			$logoImage.animate({ height: "44px" }, animationDuration);
			$logo.animate({ paddingTop: "8px" }, animationDuration);
			$navLinks.animate({ minHeight: "65px" }, animationDuration);
		}
	}

	function updateHeader() {
		var isDesktop = $(window).width() > 800;
		var shouldBeCompact = isDesktop && $(window).scrollTop() > 80;

		if (shouldBeCompact === compact) {
			return;
		}

		compact = shouldBeCompact;
		animateHeader(compact);
	}

	$(window).on("scroll resize", updateHeader);

	$(function () {
		updateHeader();

		// Affiche le texte du logo au survol, s'il existe dans la page.
		$("#logo").hover(
			function () {
				$("#kabanologotext").stop(true, true).show(100);
			},
			function () {
				$("#kabanologotext").stop(true, true).hide(100);
			}
		);
	});
})(jQuery);