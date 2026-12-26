<?php
/**
 * Title: Header
 * Slug: kestrel-ridge/header
 * Categories: header
 * Block Types: core/template-part/header
 * Inserter: no
 * Description: Company name, menu, phone number and the inspection button.
 *
 * @package Kestrel_Ridge
 */

?>
<!-- wp:group {"align":"full","className":"kr-header","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull kr-header"><!-- wp:group {"align":"wide","className":"kr-header__row","layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between"}} -->
<div class="wp-block-group alignwide kr-header__row"><!-- wp:site-title {"level":0,"className":"kr-header__name"} /-->

<!-- wp:navigation {"openSubmenusOnClick":true,"overlayMenu":"mobile","icon":"menu","overlayBackgroundColor":"base","overlayTextColor":"contrast","className":"kr-header__nav","layout":{"type":"flex","justifyContent":"right"},"ariaLabel":"Primary"} -->
<!-- wp:navigation-submenu {"label":"Services","kind":"custom"} -->
<!-- wp:navigation-link {"label":"Storm Damage Inspection","url":"/roof-inspection/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"Leak Repair","url":"/leak-repair/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"Shingle \u0026 Flashing Repair","url":"/shingle-flashing-repair/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"Roof Replacement","url":"/roof-replacement/","kind":"custom"} /-->
<!-- /wp:navigation-submenu -->

<!-- wp:navigation-link {"label":"Service Area","url":"/service-area/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"FAQ","url":"/faq/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"About","url":"/about/","kind":"custom"} /-->

<!-- wp:navigation-link {"label":"Contact","url":"/contact/","kind":"custom"} /-->
<!-- /wp:navigation -->

<!-- wp:group {"className":"kr-header__cta","layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group kr-header__cta"><!-- wp:paragraph {"className":"kr-header__phone"} -->
<p class="kr-header__phone"><a href="tel:+19705550100">(970) 555-0100</a></p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact/">Request a free inspection</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
