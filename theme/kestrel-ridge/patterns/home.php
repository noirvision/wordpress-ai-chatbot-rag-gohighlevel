<?php
/**
 * Title: Home
 * Slug: kestrel-ridge/home
 * Categories: kestrel-ridge
 * Post Types: page
 * Viewport width: 1440
 * Description: The whole home page: the first screen and four sections under their headings.
 *
 * The site build script writes this markup into the content of the Home page.
 * Section numbers are drawn by the stylesheet, they are not part of the text.
 *
 * @package Kestrel_Ridge
 */

?>
<!-- wp:group {"tagName":"section","align":"full","className":"kr-hero","layout":{"type":"constrained"}} -->
<section class="wp-block-group alignfull kr-hero"><!-- wp:heading {"level":1,"align":"wide","className":"kr-hero__title"} -->
<h1 class="wp-block-heading alignwide kr-hero__title">Residential Roofing in Fort Collins, Colorado</h1>
<!-- /wp:heading -->

<!-- wp:columns {"align":"wide","className":"kr-hero__lower"} -->
<div class="wp-block-columns alignwide kr-hero__lower"><!-- wp:column {"width":"34%","className":"kr-hero__text kr-numbered"} -->
<div class="wp-block-column kr-hero__text kr-numbered" style="flex-basis:34%"><!-- wp:paragraph {"className":"kr-hero__intro"} -->
<p class="kr-hero__intro">Kestrel Ridge Roofing is a small family roofing company serving residential homes in Fort Collins, Colorado. Whether your roof needs an inspection after a storm, a repair, or a full replacement, a roofer can take a look. The inspection is free.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons -->
<div class="wp-block-buttons"><!-- wp:button -->
<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact/">Request a free inspection</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66%"} -->
<div class="wp-block-column" style="flex-basis:66%"><?php
echo kestrel_ridge_image_block( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block markup, escaped inside the helper.
	'shingle-roof-gable.webp',
	'An asphalt shingle roof with a triangular gable window, bare trees behind it',
	'Asphalt shingles and a gable window'
);
?></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","align":"full","className":"kr-section kr-section\u002d\u002dsurface","layout":{"type":"constrained"}} -->
<section class="wp-block-group alignfull kr-section kr-section--surface"><!-- wp:columns {"align":"wide","className":"kr-section__grid"} -->
<div class="wp-block-columns alignwide kr-section__grid"><!-- wp:column {"width":"34%","className":"kr-section__head kr-numbered"} -->
<div class="wp-block-column kr-section__head kr-numbered" style="flex-basis:34%"><!-- wp:heading -->
<h2 class="wp-block-heading">Roofing services we offer</h2>
<!-- /wp:heading --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66%","className":"kr-section__body"} -->
<div class="wp-block-column kr-section__body" style="flex-basis:66%"><!-- wp:paragraph -->
<p>We offer four residential roofing services for homeowners:</p>
<!-- /wp:paragraph -->

<!-- wp:list {"className":"kr-rows"} -->
<ul class="wp-block-list kr-rows"><!-- wp:list-item -->
<li><a href="/roof-inspection/">Storm damage inspection</a> — checking your roof after wind and hail.</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/leak-repair/">Leak repair</a> — finding and repairing roof leaks.</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a class="kr-wrap" href="/shingle-flashing-repair/">Shingle and flashing repair</a> — replacing blown-off shingles and repairing flashing.</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li><a href="/roof-replacement/">Roof replacement</a> — full residential roof replacement.</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:paragraph -->
<p>To see the types of work we do not take on, visit our <a href="/about/">about page</a>.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","align":"full","className":"kr-section","layout":{"type":"constrained"}} -->
<section class="wp-block-group alignfull kr-section"><!-- wp:columns {"align":"wide","className":"kr-section__grid"} -->
<div class="wp-block-columns alignwide kr-section__grid"><!-- wp:column {"width":"34%","className":"kr-section__head kr-numbered"} -->
<div class="wp-block-column kr-section__head kr-numbered" style="flex-basis:34%"><!-- wp:heading -->
<h2 class="wp-block-heading">Where Kestrel Ridge Roofing works</h2>
<!-- /wp:heading --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66%","className":"kr-section__body"} -->
<div class="wp-block-column kr-section__body" style="flex-basis:66%"><!-- wp:paragraph -->
<p>Kestrel Ridge Roofing works on residential homes in Fort Collins, Loveland, Timnath, Wellington, and Laporte. Check the exact ZIP codes we cover on our <a href="/service-area/">service area page</a> before you send a request.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","align":"full","className":"kr-section","layout":{"type":"constrained"}} -->
<section class="wp-block-group alignfull kr-section"><!-- wp:columns {"align":"wide","className":"kr-section__grid"} -->
<div class="wp-block-columns alignwide kr-section__grid"><!-- wp:column {"width":"34%","className":"kr-section__head kr-numbered"} -->
<div class="wp-block-column kr-section__head kr-numbered" style="flex-basis:34%"><!-- wp:heading -->
<h2 class="wp-block-heading">Free roof inspections</h2>
<!-- /wp:heading --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66%","className":"kr-section__body"} -->
<div class="wp-block-column kr-section__body" style="flex-basis:66%"><!-- wp:paragraph -->
<p>A roof inspection from Kestrel Ridge Roofing is free. You can read what a roofer checks on our <a class="kr-wrap" href="/roof-inspection/">storm damage inspection page</a> or send a request through our <a href="/contact/">contact page</a>.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></section>
<!-- /wp:group -->

<!-- wp:group {"tagName":"section","align":"full","className":"kr-section","layout":{"type":"constrained"}} -->
<section class="wp-block-group alignfull kr-section"><!-- wp:columns {"align":"wide","className":"kr-section__grid"} -->
<div class="wp-block-columns alignwide kr-section__grid"><!-- wp:column {"width":"34%","className":"kr-section__head kr-numbered"} -->
<div class="wp-block-column kr-section__head kr-numbered" style="flex-basis:34%"><!-- wp:heading -->
<h2 class="wp-block-heading">Business hours and phone number</h2>
<!-- /wp:heading --></div>
<!-- /wp:column -->

<!-- wp:column {"width":"66%","className":"kr-section__body"} -->
<div class="wp-block-column kr-section__body" style="flex-basis:66%"><!-- wp:paragraph -->
<p>You can reach Kestrel Ridge Roofing by phone at <span class="kr-nowrap">(970) 555-0100</span> during our business hours, Monday to Friday, 8 am to 5 pm. For our holiday schedule or to send an online request, visit our <a href="/contact/">contact page</a> or check our <a href="/faq/">FAQ</a>.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns --></section>
<!-- /wp:group -->
