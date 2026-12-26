<?php
/**
 * Title: Footer
 * Slug: kestrel-ridge/footer
 * Categories: footer
 * Block Types: core/template-part/footer
 * Inserter: no
 * Description: Company name, contact details, page links and the copyright line.
 *
 * @package Kestrel_Ridge
 */

?>
<!-- wp:group {"align":"full","className":"kr-footer","layout":{"type":"constrained"}} -->
<div class="wp-block-group alignfull kr-footer"><!-- wp:columns {"align":"wide","className":"kr-footer__grid"} -->
<div class="wp-block-columns alignwide kr-footer__grid"><!-- wp:column {"width":"34%"} -->
<div class="wp-block-column" style="flex-basis:34%"><!-- wp:paragraph {"className":"kr-footer__name"} -->
<p class="kr-footer__name">Kestrel Ridge Roofing</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"26%"} -->
<div class="wp-block-column" style="flex-basis:26%"><!-- wp:paragraph -->
<p><a href="tel:+19705550100">(970) 555-0100</a></p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Monday to Friday, 8 am to 5 pm</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Fort Collins, CO</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p><a href="mailto:office@kestrelridge.example">office@kestrelridge.example</a></p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"20%"} -->
<div class="wp-block-column" style="flex-basis:20%"><!-- wp:list {"className":"kr-footer__links"} -->
<ul class="wp-block-list kr-footer__links"><!-- wp:list-item -->
<li><a href="/roof-inspection/">Storm Damage Inspection</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/leak-repair/">Leak Repair</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/shingle-flashing-repair/">Shingle &amp; Flashing Repair</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/roof-replacement/">Roof Replacement</a></li>
<!-- /wp:list-item --></ul>
<!-- /wp:list --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"20%"} -->
<div class="wp-block-column" style="flex-basis:20%"><!-- wp:list {"className":"kr-footer__links"} -->
<ul class="wp-block-list kr-footer__links"><!-- wp:list-item -->
<li><a href="/">Home</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/service-area/">Service Area</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/faq/">FAQ</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/about/">About</a></li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/contact/">Contact</a></li>
<!-- /wp:list-item --></ul>
<!-- /wp:list --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:group {"align":"wide","className":"kr-footer__bottom","layout":{"type":"flex","flexWrap":"nowrap"}} -->
<div class="wp-block-group alignwide kr-footer__bottom"><!-- wp:paragraph -->
<p>© <?php echo esc_html( wp_date( 'Y' ) ); ?> Kestrel Ridge Roofing</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p><a href="/privacy/">Privacy</a></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
