<?php
/**
 * Title: 404
 * Slug: kestrel-ridge/hidden-404
 * Template Types: 404
 * Inserter: no
 * Description: The "page not found" template: a heading and links to Home and Contact.
 *
 * @package Kestrel_Ridge
 */

?>
<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","className":"kr-404","layout":{"type":"constrained"}} -->
<main class="wp-block-group kr-404"><!-- wp:heading {"level":1,"align":"wide"} -->
<h1 class="wp-block-heading alignwide">Page not found</h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"align":"wide"} -->
<p class="alignwide">Go to the <a href="/">home page</a> or the <a href="/contact/">contact page</a>.</p>
<!-- /wp:paragraph --></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->
