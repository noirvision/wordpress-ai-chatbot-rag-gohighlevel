#!/bin/bash
# Builds the pages of the site from the theme's patterns.
#
# Runs on the server as the site's system user; scripts/build-site.sh copies this
# file and pages.tsv there and starts it:
#   sudo -u kestrel bash build-site.sh --pages=pages.tsv
#
# pages.tsv lists the pages, one per line, tab-separated:
#   key   slug   title   pattern   schema   meta title   meta description
# "schema" names the schema.org type the theme adds to the page ("FAQPage") or
# is "-". The page with the key "home" becomes the front page.
#
# What the script does, each step only when something differs:
#   1. activates the kestrel-ridge theme;
#   2. imports the photos the patterns need from the theme's assets/photos/ into
#      the media library (WP-CLI "media import"), one attachment per file;
#   3. writes the rendered markup of each pattern into the content of its page
#      and stores its title, description and schema.org type in the post meta
#      the theme reads (inc/head.php);
#   4. makes the "home" page the front page and clears the default tagline;
#   5. puts the site icon (assets/icon/site-icon.png) into the media library, in the
#      sizes WordPress uses for icons, and chooses it as the icon of the site;
#   6. empties the page cache (mu-plugins/kestrel-cache.php), every time.
#
# Options:
#   --pages=<file> the list of pages (required)
#   --prune        delete theme photos in the media library no page uses
#   --path=<dir>   WordPress directory (default /var/www/kestrel/public)
#
# A second run changes nothing: attachments are found by the
# "_kestrel_ridge_source" meta key, pages by "_kestrel_ridge_page".

set -euo pipefail

main() {
	local wp_path=/var/www/kestrel/public prune=0 theme=kestrel-ridge pages_file="" arg

	for arg in "$@"; do
		case "$arg" in
			--prune) prune=1 ;;
			--path=*) wp_path="${arg#*=}" ;;
			--pages=*) pages_file="${arg#*=}" ;;
			*) echo "Unknown argument: $arg" >&2; exit 2 ;;
		esac
	done
	[ -r "$pages_file" ] || { echo "Give the list of pages: --pages=<file>" >&2; exit 2; }

	export WP_CLI_CACHE_DIR=/tmp/wp-cli-kestrel

	# Posts are written as the first administrator, so that markup is saved unfiltered.
	local admin
	admin=$(command wp --path="$wp_path" user list --role=administrator --orderby=ID --order=ASC --field=ID </dev/null | head -n 1)
	[ -n "$admin" ] || { echo "No administrator found" >&2; exit 1; }

	wp() { command wp --path="$wp_path" --user="$admin" "$@" </dev/null; }
	wp_in() { command wp --path="$wp_path" --user="$admin" "$@"; }
	# Sets a post meta value when it differs; "-" removes it.
	set_meta() {
		local now
		now=$(KESTREL_ID="$1" KESTREL_KEY="$2" wp eval 'echo get_post_meta( (int) getenv( "KESTREL_ID" ), getenv( "KESTREL_KEY" ), true );')
		if [ "$3" = "-" ]; then
			[ -z "$now" ] || { wp post meta delete "$1" "$2" >/dev/null; echo "Meta removed: $2 of $1"; }
		elif [ "$now" != "$3" ]; then
			wp post meta update "$1" "$2" "$3" >/dev/null
			echo "Meta set: $2 of $1"
		fi
	}
	render() {
		KESTREL_PATTERN="$1" wp eval '
			$p = WP_Block_Patterns_Registry::get_instance()->get_registered( getenv( "KESTREL_PATTERN" ) );
			if ( ! $p ) { fwrite( STDERR, "Pattern not found: " . getenv( "KESTREL_PATTERN" ) . "\n" ); exit( 1 ); }
			echo $p["content"];'
	}

	# The list of pages.
	local keys=() slugs=() titles=() patterns=() schemas=() meta_titles=() meta_descriptions=()
	local key slug title pattern schema meta_title meta_description
	while IFS=$'\t' read -r key slug title pattern schema meta_title meta_description; do
		case "$key" in ''|'#'*) continue ;; esac
		[ -n "$slug" ] && [ -n "$title" ] && [ -n "$pattern" ] && [ -n "$schema" ] && [ -n "$meta_title" ] && [ -n "$meta_description" ] \
			|| { echo "Bad line in $pages_file: $key" >&2; exit 2; }
		keys+=("$key"); slugs+=("$slug"); titles+=("$title"); patterns+=("$pattern")
		schemas+=("$schema"); meta_titles+=("$meta_title"); meta_descriptions+=("$meta_description")
	done < "$pages_file"
	[ "${#keys[@]}" -gt 0 ] || { echo "No pages in $pages_file" >&2; exit 2; }

	# 1. Theme.
	if ! wp theme is-active "$theme"; then
		wp theme activate "$theme"
	fi
	local theme_dir
	theme_dir=$(wp eval 'echo get_stylesheet_directory();')
	# WordPress caches the list of the theme's pattern files per theme version:
	# without this a pattern added since the last deploy would not be found.
	wp eval 'wp_get_theme()->delete_pattern_cache();'

	# 2. Photos. A changed file replaces its attachment.
	local id file old
	for id in $(wp post list --post_type=attachment --post_status=inherit --meta_key=_kestrel_ridge_source --field=ID); do
		file=$(wp post meta get "$id" _kestrel_ridge_source)
		old=$(wp post meta get "$id" _kestrel_ridge_sha1)
		if [ -f "$theme_dir/assets/photos/$file" ] && [ "$(sha1sum < "$theme_dir/assets/photos/$file" | cut -d' ' -f1)" != "$old" ]; then
			echo "Photo changed, replacing: $file"
			wp post delete "$id" --force >/dev/null
		fi
	done

	# Until a photo is in the library a pattern points at the copy inside the theme:
	# those file names are the ones to import.
	local i content all=""
	for i in "${!keys[@]}"; do
		all+=$(render "${patterns[$i]}")$'\n'
	done
	for file in $(printf '%s' "$all" | grep -o "/themes/$theme/assets/photos/[A-Za-z0-9._-]*" | sed 's|.*/||' | sort -u); do
		id=$(wp media import "$theme_dir/assets/photos/$file" --porcelain)
		wp post meta add "$id" _kestrel_ridge_source "$file" >/dev/null
		wp post meta add "$id" _kestrel_ridge_sha1 "$(sha1sum < "$theme_dir/assets/photos/$file" | cut -d' ' -f1)" >/dev/null
		echo "Photo imported: $file -> attachment $id"
	done

	# 3. Pages.
	local page front="" now changed
	all=""
	for i in "${!keys[@]}"; do
		key=${keys[$i]}; slug=${slugs[$i]}; title=${titles[$i]}
		content=$(render "${patterns[$i]}")
		if printf '%s' "$content" | grep -q "/themes/$theme/assets/photos/"; then
			echo "A photo is still served from the theme folder, stopping" >&2
			exit 1
		fi
		all+=$content$'\n'

		page=$(wp post list --post_type=page --post_status=any --meta_key=_kestrel_ridge_page --meta_value="$key" --orderby=ID --order=ASC --field=ID | head -n 1)
		if [ -z "$page" ]; then
			page=$(printf '%s' "$content" | wp_in post create - --post_type=page --post_status=publish --post_title="$title" --post_name="$slug" --porcelain)
			wp post meta add "$page" _kestrel_ridge_page "$key" >/dev/null
			echo "Page created: $key -> $page"
		else
			changed=0
			[ "$(wp post get "$page" --field=post_content)" = "$content" ] || changed=1
			now=$(KESTREL_ID="$page" wp eval '$p = get_post( (int) getenv( "KESTREL_ID" ) ); echo $p->post_status . "|" . wp_specialchars_decode( $p->post_title ) . "|" . $p->post_name;')
			[ "$now" = "publish|$title|$slug" ] || changed=1
			if [ "$changed" = 1 ]; then
				printf '%s' "$content" | wp_in post update "$page" - --post_status=publish --post_title="$title" --post_name="$slug" >/dev/null
				echo "Page updated: $key -> $page"
			else
				echo "Page unchanged: $key -> $page"
			fi
		fi
		set_meta "$page" _kestrel_ridge_meta_title "${meta_titles[$i]}"
		set_meta "$page" _kestrel_ridge_meta_description "${meta_descriptions[$i]}"
		set_meta "$page" _kestrel_ridge_schema "${schemas[$i]}"
		[ "$key" = home ] && front=$page
	done

	# 4. Front page and tagline.
	if [ -n "$front" ]; then
		[ "$(wp option get show_on_front)" = page ] || wp option update show_on_front page
		[ "$(wp option get page_on_front)" = "$front" ] || wp option update page_on_front "$front"
	fi
	if [ "$(wp option get blogdescription)" = "Just another WordPress site" ]; then
		wp option update blogdescription ""
	fi

	# Optional: remove theme photos no page uses.
	if [ "$prune" = 1 ]; then
		for id in $(wp post list --post_type=attachment --post_status=inherit --meta_key=_kestrel_ridge_source --field=ID); do
			if ! printf '%s' "$all" | grep -q "wp-image-$id[^0-9]"; then
				wp post delete "$id" --force >/dev/null
				echo "Unused photo removed: attachment $id"
			fi
		done
	fi

	# 5. Site icon. Found by its checksum; a changed file replaces the attachment.
	local icon="$theme_dir/assets/icon/site-icon.png" sum
	if [ -f "$icon" ]; then
		sum=$(sha1sum < "$icon" | cut -d' ' -f1)
		id=$(wp post list --post_type=attachment --post_status=inherit --meta_key=_kestrel_ridge_icon --field=ID | head -n 1)
		if [ -n "$id" ] && [ "$(wp post meta get "$id" _kestrel_ridge_icon)" != "$sum" ]; then
			wp post delete "$id" --force >/dev/null
			id=""
		fi
		if [ -z "$id" ]; then
			id=$(KESTREL_ICON="$icon" KESTREL_SUM="$sum" wp eval '
				require_once ABSPATH . "wp-admin/includes/admin.php";
				require_once ABSPATH . "wp-admin/includes/class-wp-site-icon.php";
				$icon = new WP_Site_Icon();
				add_filter( "intermediate_image_sizes_advanced", array( $icon, "additional_sizes" ) );
				$copy = wp_tempnam( "site-icon.png" );
				copy( getenv( "KESTREL_ICON" ), $copy );
				$id = media_handle_sideload( array( "name" => "site-icon.png", "tmp_name" => $copy ), 0, "Site icon" );
				if ( is_wp_error( $id ) ) { fwrite( STDERR, $id->get_error_message() . "\n" ); exit( 1 ); }
				update_post_meta( $id, "_wp_attachment_context", "site-icon" );
				update_post_meta( $id, "_kestrel_ridge_icon", getenv( "KESTREL_SUM" ) );
				echo $id;')
			echo "Site icon imported: attachment $id"
		fi
		[ "$(wp option get site_icon)" = "$id" ] || { wp option update site_icon "$id" >/dev/null; echo "Site icon set: attachment $id"; }
	fi

	# 6. The pages Nginx keeps.
	wp kestrel-cache purge

	echo "Done: ${#keys[@]} pages, $(wp option get home)/"
}

main "$@"
