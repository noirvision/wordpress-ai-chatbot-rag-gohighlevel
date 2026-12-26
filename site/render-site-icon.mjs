// Draws the site icon: node render-site-icon.mjs <folder with node_modules/playwright>
// Source: theme/kestrel-ridge/assets/icon/site-icon.svg (the letter K in the theme's own Geom).
// Result: site-icon.png next to it, 512 x 512; site/build-site.sh puts it into the media library.
import { createRequire } from 'node:module';
import { pathToFileURL, fileURLToPath } from 'node:url';
import path from 'node:path';
const { chromium } = createRequire( pathToFileURL( path.resolve( process.argv[ 2 ] || '.', 'x.js' ) ) )( 'playwright' );
const svg = new URL( '../theme/kestrel-ridge/assets/icon/site-icon.svg', import.meta.url );
const browser = await chromium.launch();
const page = await browser.newPage( { viewport: { width: 512, height: 512 } } );
await page.goto( svg.href );
await page.evaluate( () => document.fonts.ready );
await page.waitForTimeout( 300 );
await page.screenshot( { path: fileURLToPath( new URL( 'site-icon.png', svg ) ) } );
await browser.close();
