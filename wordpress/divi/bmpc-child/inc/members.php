<?php
/**
 * Member profiles (সদস্য).
 *
 * - The post type "bmpc_member" and its fields ("সদস্যের তথ্য") are managed in ACF (ACF → Post Types / Field Groups;
 *   exported to wordpress/acf/). This file only adds behaviour:
 * - every join-form submission becomes a member profile (status "আবেদন জমা");
 * - the photo is copied to the Media Library for the public directory;
 * - uploaded ID documents stay in Fluent Forms' folder, which is closed to the web, and open for admins only;
 * - approving a member assigns the next member number (BMPC-২০২৬-০০০১);
 * - admin list columns and a status filter;
 * - the public directory shortcode [bmpc_members]: a text list, 50 per page (approved members only: name, parent's name, district),
 *   with a letter bar (honorifics skipped), sorting, and division / district / পিতা-মাতা filters;
 * - a public profile page per approved member at /members/<id>/ (same details plus member number).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const BMPC_MEMBER_TYPE = 'bmpc_member';

/** Status values stored in the ACF "status" field, with their Bangla labels. */
function bmpc_member_statuses() {
	return array(
		'submitted' => 'আবেদন জমা',
		'review'    => 'যাচাই চলছে',
		'approved'  => 'অনুমোদিত',
		'rejected'  => 'বাতিল',
	);
}

/** Only the membership form creates profiles (matched by title, so a re-import with a new ID still works). */
function bmpc_is_join_form( $form ) {
	$title = is_object( $form ) && isset( $form->title ) ? (string) $form->title : '';
	return 0 === strpos( $title, 'সদস্য আবেদন ফর্ম' );
}

/** Save one field: through ACF when it is loaded (keeps the field reference), plain post meta otherwise. */
function bmpc_member_set( $post_id, $name, $value ) {
	if ( function_exists( 'update_field' ) ) {
		update_field( 'field_bmpc_' . $name, $value, $post_id );
	} else {
		update_post_meta( $post_id, $name, $value );
	}
}

function bmpc_member_get( $post_id, $name ) {
	return function_exists( 'get_field' ) ? get_field( $name, $post_id ) : get_post_meta( $post_id, $name, true );
}

/** Map an uploaded file URL inside wp-content/uploads to its path on disk (false if it is anywhere else). */
function bmpc_upload_url_to_path( $url ) {
	$up   = wp_get_upload_dir();
	$base = trailingslashit( $up['baseurl'] );
	$url  = set_url_scheme( (string) $url, wp_parse_url( $base, PHP_URL_SCHEME ) );
	if ( 0 !== strpos( $url, $base ) ) { return false; }
	$rel  = ltrim( substr( $url, strlen( $base ) ), '/' );
	if ( false !== strpos( $rel, '..' ) ) { return false; }
	$path = trailingslashit( $up['basedir'] ) . $rel;
	return file_exists( $path ) ? $path : false;
}

/** Form value → plain string (radios and selects arrive as strings, checkboxes as arrays). */
function bmpc_form_value( $data, $key ) {
	if ( ! isset( $data[ $key ] ) ) { return ''; }
	$v = $data[ $key ];
	if ( is_array( $v ) ) { $v = implode( ', ', array_filter( array_map( 'strval', $v ) ) ); }
	return sanitize_text_field( (string) $v );
}

/**
 * Sort name and first letter for the directory: honorifics such as মোঃ / মোছাঃ / ডাঃ are skipped, so
 * "মোঃ রফিকুল ইসলাম" sorts and files under র. Stored as hidden meta (_bmpc_name_sort, _bmpc_initial).
 */
function bmpc_name_index( $name ) {
	$n = trim( preg_replace( '/\s+/u', ' ', (string) $name ) );
	$titles = '(?:মো(?:হা)?\s*[ঃ:.]|মোছা\s*[ঃ:.]|মোসা\s*[ঃ:.]|মোসাম্মৎ|মোছাম্মৎ|মিসেস|মিস|ডা\s*[ঃ:.]|ইঞ্জি\s*[ঃ:.]|অ্যাডভোকেট|এডভোকেট|অধ্যাপক|প্রফেসর|Md\.?|Mst\.?|Mrs\.?|Dr\.?)';
	$prev = null;
	while ( $prev !== $n ) { $prev = $n; $n = trim( preg_replace( '/^' . $titles . '\s*/u', '', $n ) ); }
	$sort = $n;
	$first = mb_substr( $n, 0, 1 );
	$next  = mb_substr( $n, 1, 1 );
	if ( "\u{09BC}" === $next && in_array( $first, array( 'য', 'ড', 'ঢ' ), true ) ) {
		$first = array( 'য' => 'য়', 'ড' => 'ড়', 'ঢ' => 'ঢ়' )[ $first ];
	}
	if ( preg_match( '/^[a-z]$/i', $first ) ) { $first = strtoupper( $first ); }
	return array( $sort, $first );
}

function bmpc_member_index( $post_id ) {
	list( $sort, $initial ) = bmpc_name_index( bmpc_member_get( $post_id, 'name_bn' ) );
	update_post_meta( $post_id, '_bmpc_name_sort', $sort );
	update_post_meta( $post_id, '_bmpc_initial', $initial );
}

/**
 * Trim solid black or white bands from the top and bottom of a photo (phone screenshots of photos often have them),
 * so the directory card shows the face. Cuts only when both ends have a band taller than 4% of the image. Needs GD.
 */
function bmpc_trim_photo_bars( $att ) {
	$file = get_attached_file( $att );
	if ( ! $file || ! function_exists( 'imagecreatefromstring' ) ) { return; }
	$img = @imagecreatefromstring( (string) @file_get_contents( $file ) ); // phpcs:ignore
	if ( ! $img ) { return; }
	$w = imagesx( $img ); $h = imagesy( $img );
	$flat = function ( $y ) use ( $img, $w ) {
		$dark = 0; $light = 0; $n = 0;
		for ( $x = 0; $x < $w; $x += max( 1, intdiv( $w, 60 ) ) ) {
			$c = imagecolorat( $img, $x, $y ); $r = ( $c >> 16 ) & 255; $g = ( $c >> 8 ) & 255; $b = $c & 255;
			$max = max( $r, $g, $b ); $min = min( $r, $g, $b );
			if ( $max < 30 ) { $dark++; } elseif ( $min > 235 ) { $light++; }
			$n++;
		}
		return $n && ( $dark / $n > 0.92 || $light / $n > 0.92 );
	};
	$top = 0; while ( $top < $h / 2 && $flat( $top ) ) { $top++; }
	$bot = 0; while ( $bot < $h / 2 && $flat( $h - 1 - $bot ) ) { $bot++; }
	imagedestroy( $img );
	// Screenshot letterboxing has bands at both ends; a dark or white backdrop above a head does not, so leave those alone.
	if ( $top < $h * 0.04 || $bot < $h * 0.04 ) { return; }
	$ed = wp_get_image_editor( $file );
	if ( is_wp_error( $ed ) || is_wp_error( $ed->crop( 0, $top, $w, $h - $top - $bot ) ) ) { return; }
	$saved = $ed->save( preg_replace( '/(\.[a-z]+)$/i', '-trim$1', $file ) );
	if ( is_wp_error( $saved ) ) { return; }
	update_attached_file( $att, $saved['path'] );
	wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $saved['path'] ) );
}

/* ------------------------------------------------------------------ */
/* 1. Join form submission → member profile                            */
/* ------------------------------------------------------------------ */
add_action( 'fluentform/submission_inserted', 'bmpc_member_from_submission', 20, 3 );

/** $submitted: entry time as a MySQL datetime (site time) when importing older entries; empty for new submissions. */
function bmpc_member_from_submission( $entry_id, $data, $form, $submitted = '' ) {
	if ( ! bmpc_is_join_form( $form ) || ! post_type_exists( BMPC_MEMBER_TYPE ) ) { return; }

	$name = bmpc_form_value( $data, 'name_bn' );
	$post_id = wp_insert_post( array(
		'post_type'   => BMPC_MEMBER_TYPE,
		'post_status' => 'publish', // the type is admin-only; "status" below decides what is public
		'post_title'  => $name ? $name : 'নাম ছাড়া আবেদন',
		'post_date'   => $submitted ? $submitted : current_time( 'mysql' ),
	), true );
	if ( is_wp_error( $post_id ) || ! $post_id ) { return; }

	$map = array(
		'name_bn' => 'name_bn', 'name_en' => 'name_en', 'dob' => 'dob', 'gender' => 'gender', 'blood' => 'blood',
		'job' => 'job', 'workplace' => 'workplace', 'location' => 'location',
		'relation' => 'parent_relation', 'ff_status' => 'parent_status', 'ff_name' => 'parent_name', 'gazette' => 'gazette',
		'id_type' => 'id_type', 'nid' => 'nid', 'phone' => 'phone', 'email' => 'email',
		'division' => 'division', 'district' => 'district', 'upazila' => 'upazila', 'village' => 'village',
		'postcode' => 'postcode', 'address' => 'address', 'abroad_city' => 'abroad_city', 'abroad_country' => 'abroad_country',
	);
	foreach ( $map as $form_key => $field ) {
		$value = 'address' === $form_key && isset( $data['address'] ) ? sanitize_textarea_field( (string) $data['address'] ) : bmpc_form_value( $data, $form_key );
		if ( '' !== $value ) { bmpc_member_set( $post_id, $field, $value ); }
	}
	bmpc_member_set( $post_id, 'status', 'submitted' );
	bmpc_member_set( $post_id, 'show_in_directory', 1 );
	bmpc_member_set( $post_id, 'entry_id', (int) $entry_id );
	bmpc_member_set( $post_id, 'submitted_at', bmpc_bn_date( $submitted ? strtotime( get_gmt_from_date( $submitted ) . ' UTC' ) : null ) );
	bmpc_member_index( $post_id );

	// Photo: copy into the Media Library (public, for the directory). The original stays with the entry.
	$photos = isset( $data['photo'] ) ? (array) $data['photo'] : array();
	if ( $photos ) {
		$src = bmpc_upload_url_to_path( reset( $photos ) );
		if ( $src ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$tmp = wp_tempnam( basename( $src ) );
			if ( $tmp && copy( $src, $tmp ) ) {
				$ext  = strtolower( pathinfo( $src, PATHINFO_EXTENSION ) );
				$file = array( 'name' => 'bmpc-member-' . $post_id . '.' . $ext, 'tmp_name' => $tmp );
				$att  = media_handle_sideload( $file, $post_id, $name );
				if ( is_wp_error( $att ) ) {
					wp_delete_file( $tmp );
				} else {
					update_post_meta( $att, '_wp_attachment_image_alt', $name );
					bmpc_trim_photo_bars( $att );
					set_post_thumbnail( $post_id, $att );
					bmpc_member_set( $post_id, 'photo', $att );
				}
			}
		}
	}

	// Documents: remember where they are; they are served to admins by bmpc_member_doc() below.
	$docs = array();
	foreach ( array( 'doc_cert' => 'বীর মুক্তিযোদ্ধা সনদ / গেজেট / পরিচয়পত্র', 'doc_nid' => 'NID / পাসপোর্ট', 'photo' => 'পাসপোর্ট সাইজ ছবি (মূল ফাইল)' ) as $key => $label ) {
		foreach ( isset( $data[ $key ] ) ? (array) $data[ $key ] : array() as $url ) {
			$path = bmpc_upload_url_to_path( $url );
			if ( $path ) {
				$docs[] = array( 'label' => $label, 'path' => str_replace( trailingslashit( wp_get_upload_dir()['basedir'] ), '', $path ) );
			}
		}
	}
	update_post_meta( $post_id, '_bmpc_docs', $docs );
}

/* ------------------------------------------------------------------ */
/* 1b. One-time import: applications sent before profiles existed       */
/* ------------------------------------------------------------------ */
add_action( 'admin_menu', function () {
	add_submenu_page( 'edit.php?post_type=' . BMPC_MEMBER_TYPE, 'আগের আবেদন যোগ করুন', 'আগের আবেদন যোগ করুন', 'manage_options', 'bmpc-import', 'bmpc_member_import_page' );
} );

/** The join form row and the IDs of its entries that have no profile yet (oldest first). */
function bmpc_member_unlinked_entries() {
	global $wpdb;
	$forms = $wpdb->prefix . 'fluentform_forms';
	$subs  = $wpdb->prefix . 'fluentform_submissions';
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $subs ) ) ) { return array( null, array() ); }
	$form = $wpdb->get_row( $wpdb->prepare( "SELECT id, title FROM {$forms} WHERE title LIKE %s ORDER BY id DESC LIMIT 1", $wpdb->esc_like( 'সদস্য আবেদন ফর্ম' ) . '%' ) );
	if ( ! $form ) { return array( null, array() ); }
	$linked = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		"SELECT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE pm.meta_key = 'entry_id' AND p.post_type = %s AND p.post_status <> 'auto-draft'", BMPC_MEMBER_TYPE ) ) );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at FROM {$subs} WHERE form_id = %d AND status <> 'trashed' ORDER BY id ASC", $form->id ) );
	$todo = array();
	foreach ( (array) $rows as $r ) { if ( ! in_array( (int) $r->id, $linked, true ) ) { $todo[] = $r; } }
	return array( $form, $todo );
}

function bmpc_member_import_page() {
	if ( ! current_user_can( 'manage_options' ) ) { return; }
	global $wpdb;
	echo '<div class="wrap"><h1>আগের আবেদন যোগ করুন</h1>';
	echo '<p>সদস্য প্রোফাইল চালু হওয়ার আগে যে আবেদনগুলো জমা পড়েছিল, সেগুলোর প্রোফাইল এখান থেকে তৈরি করুন। নতুন আবেদনের প্রোফাইল নিজে থেকেই তৈরি হয়।</p>';
	if ( isset( $_POST['bmpc_import'] ) && check_admin_referer( 'bmpc_import' ) ) {
		list( $form, $todo ) = bmpc_member_unlinked_entries();
		$done = 0;
		foreach ( $todo as $row ) {
			$response = $wpdb->get_var( $wpdb->prepare( "SELECT response FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d", $row->id ) );
			$data = json_decode( (string) $response, true );
			if ( ! is_array( $data ) ) { continue; }
			bmpc_member_from_submission( (int) $row->id, $data, $form, $row->created_at );
			$done++;
		}
		echo '<div class="notice notice-success"><p>' . esc_html( bmpc_bn_num( (string) $done ) ) . 'টি প্রোফাইল তৈরি হয়েছে। এখন <a href="' . esc_url( admin_url( 'edit.php?post_type=' . BMPC_MEMBER_TYPE ) ) . '">সব সদস্য</a> থেকে যাচাই করে অনুমোদন দিন।</p></div>';
	}
	list( $form, $todo ) = bmpc_member_unlinked_entries();
	if ( ! $form ) { echo '<p>সদস্য আবেদন ফর্মটি পাওয়া যায়নি।</p></div>'; return; }
	if ( ! $todo ) { echo '<p><strong>সব আবেদনের প্রোফাইল তৈরি হয়ে গেছে।</strong> যোগ করার মতো কিছু নেই।</p></div>'; return; }
	echo '<p>প্রোফাইল ছাড়া আবেদন: <strong>' . esc_html( bmpc_bn_num( (string) count( $todo ) ) ) . 'টি</strong> (এন্ট্রি নম্বর ' . esc_html( implode( ', ', wp_list_pluck( $todo, 'id' ) ) ) . ')।</p>';
	echo '<form method="post">';
	wp_nonce_field( 'bmpc_import' );
	echo '<p><button class="button button-primary" name="bmpc_import" value="1">এগুলোর প্রোফাইল তৈরি করুন</button></p>';
	echo '<p class="description">প্রতিটি প্রোফাইল "আবেদন জমা" অবস্থায় তৈরি হবে, তাই অনুমোদন না দেওয়া পর্যন্ত সদস্য তালিকায় দেখা যাবে না। আবার চাপলেও একই আবেদন দুবার যোগ হবে না।</p>';
	echo '</form></div>';
}

/* ------------------------------------------------------------------ */
/* 2. Uploaded documents: closed to the web, open to admins            */
/* ------------------------------------------------------------------ */

/**
 * Close Fluent Forms' upload folder to direct web access (ID scans live there). The temp folder stays open, because
 * the form shows a preview of each file while it is being filled in. Runs on admin page loads; writes only once.
 */
add_action( 'admin_init', 'bmpc_protect_form_uploads' );
function bmpc_protect_form_uploads() {
	$dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'fluentform';
	if ( ! is_dir( $dir ) ) { return; }
	$deny  = "# BMPC: member documents are opened through WordPress (admins only).\n"
		. "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Deny,Allow\nDeny from all\n</IfModule>\n";
	$allow = "# BMPC: previews while the form is being filled in.\n"
		. "<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Allow,Deny\nAllow from all\n</IfModule>\n";
	$files = array( $dir . '/.htaccess' => $deny );
	if ( is_dir( $dir . '/temp' ) ) { $files[ $dir . '/temp/.htaccess' ] = $allow; }
	foreach ( $files as $path => $rules ) {
		$current = file_exists( $path ) ? (string) @file_get_contents( $path ) : ''; // phpcs:ignore
		if ( false === strpos( $current, '# BMPC:' ) ) {
			@file_put_contents( $path, $rules . "\n" . $current ); // phpcs:ignore -- keeps Fluent's own rules below ours
		}
	}
}

/** "কাগজপত্র" box on the member edit screen. */
add_action( 'add_meta_boxes_' . BMPC_MEMBER_TYPE, function () {
	add_meta_box( 'bmpc-member-docs', 'কাগজপত্র', 'bmpc_member_docs_box', BMPC_MEMBER_TYPE, 'side', 'high' );
} );

function bmpc_member_docs_box( $post ) {
	$docs = (array) get_post_meta( $post->ID, '_bmpc_docs', true );
	$docs = array_filter( $docs );
	if ( ! $docs ) { echo '<p>কোনো কাগজপত্র জমা দেওয়া হয়নি।</p>'; return; }
	echo '<ul style="margin:0">';
	foreach ( array_values( $docs ) as $i => $doc ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=bmpc_doc&post=' . $post->ID . '&i=' . $i ), 'bmpc_doc_' . $post->ID );
		echo '<li style="margin:0 0 8px"><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $doc['label'] ) . '</a></li>';
	}
	echo '</ul><p class="description">শুধু অ্যাডমিন খুলতে পারেন। সরাসরি লিংকে ফাইলগুলো বন্ধ।</p>';
}

add_action( 'admin_post_bmpc_doc', 'bmpc_member_doc' );
function bmpc_member_doc() {
	$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	$i       = isset( $_GET['i'] ) ? absint( $_GET['i'] ) : 0;
	check_admin_referer( 'bmpc_doc_' . $post_id );
	if ( ! $post_id || BMPC_MEMBER_TYPE !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		wp_die( 'এই ফাইল দেখার অনুমতি নেই।', 403 );
	}
	$docs = array_values( array_filter( (array) get_post_meta( $post_id, '_bmpc_docs', true ) ) );
	if ( empty( $docs[ $i ]['path'] ) ) { wp_die( 'ফাইল পাওয়া যায়নি।', 404 ); }
	$base = trailingslashit( wp_get_upload_dir()['basedir'] );
	$path = realpath( $base . $docs[ $i ]['path'] );
	if ( ! $path || 0 !== strpos( $path, realpath( $base ) ) || ! is_readable( $path ) ) { wp_die( 'ফাইল পাওয়া যায়নি।', 404 ); }
	$type = wp_check_filetype( $path );
	nocache_headers();
	header( 'Content-Type: ' . ( $type['type'] ? $type['type'] : 'application/octet-stream' ) );
	header( 'Content-Disposition: inline; filename="' . basename( $path ) . '"' );
	header( 'Content-Length: ' . filesize( $path ) );
	header( 'X-Robots-Tag: noindex' );
	readfile( $path ); // phpcs:ignore
	exit;
}

/* ------------------------------------------------------------------ */
/* 3. Approval → member number; keep title in sync; refresh directory  */
/* ------------------------------------------------------------------ */
add_action( 'acf/save_post', 'bmpc_member_saved', 20 );
add_action( 'save_post_' . BMPC_MEMBER_TYPE, function ( $post_id ) {
	if ( ! function_exists( 'acf' ) ) { bmpc_member_saved( $post_id ); }
}, 20 );

function bmpc_member_saved( $post_id ) {
	if ( ! is_numeric( $post_id ) || BMPC_MEMBER_TYPE !== get_post_type( $post_id ) || wp_is_post_revision( $post_id ) ) { return; }
	$status = bmpc_member_get( $post_id, 'status' );
	if ( 'approved' === $status && ! bmpc_member_get( $post_id, 'member_no' ) ) {
		$seq = (int) get_option( 'bmpc_member_seq', 0 ) + 1;
		update_option( 'bmpc_member_seq', $seq, false );
		bmpc_member_set( $post_id, 'member_no', 'BMPC-' . bmpc_bn_num( wp_date( 'Y' ) ) . '-' . bmpc_bn_num( str_pad( (string) $seq, 4, '0', STR_PAD_LEFT ) ) );
	}
	bmpc_member_index( $post_id );
	$name = bmpc_member_get( $post_id, 'name_bn' );
	if ( $name && get_the_title( $post_id ) !== $name ) {
		remove_action( 'acf/save_post', 'bmpc_member_saved', 20 );
		wp_update_post( array( 'ID' => $post_id, 'post_title' => $name ) );
		add_action( 'acf/save_post', 'bmpc_member_saved', 20 );
	}
	// The member type is not public, so LiteSpeed Cache does not purge the directory page on its own.
	$page = get_page_by_path( 'members' );
	if ( $page ) { do_action( 'litespeed_purge_post', $page->ID ); }
	do_action( 'litespeed_purge_url', bmpc_member_url( $post_id ) );
}

/* ------------------------------------------------------------------ */
/* 4. Admin list: columns and status filter                            */
/* ------------------------------------------------------------------ */
add_filter( 'manage_' . BMPC_MEMBER_TYPE . '_posts_columns', function ( $cols ) {
	return array(
		'cb'          => $cols['cb'],
		'bmpc_photo'  => 'ছবি',
		'title'       => 'নাম',
		'bmpc_no'     => 'সদস্য নম্বর',
		'bmpc_dist'   => 'জেলা',
		'bmpc_parent' => 'বীর মুক্তিযোদ্ধা',
		'bmpc_status' => 'অবস্থা',
		'date'        => 'আবেদনের তারিখ',
	);
} );

add_action( 'manage_' . BMPC_MEMBER_TYPE . '_posts_custom_column', function ( $col, $post_id ) {
	switch ( $col ) {
		case 'bmpc_photo':
			echo get_the_post_thumbnail( $post_id, array( 48, 48 ), array( 'style' => 'width:48px;height:48px;object-fit:cover;border-radius:2px' ) ); // phpcs:ignore
			break;
		case 'bmpc_no':
			echo esc_html( (string) bmpc_member_get( $post_id, 'member_no' ) );
			break;
		case 'bmpc_dist':
			echo esc_html( (string) bmpc_member_get( $post_id, 'district' ) );
			break;
		case 'bmpc_parent':
			$rel = (string) bmpc_member_get( $post_id, 'parent_relation' );
			echo esc_html( trim( (string) bmpc_member_get( $post_id, 'parent_name' ) . ( $rel ? ' (' . str_replace( 'বীর মুক্তিযোদ্ধা ', '', $rel ) . ')' : '' ) ) );
			break;
		case 'bmpc_status':
			$s      = (string) bmpc_member_get( $post_id, 'status' );
			$labels = bmpc_member_statuses();
			$colors = array( 'submitted' => '#8a6d00', 'review' => '#1f5f9c', 'approved' => '#0B5B3E', 'rejected' => '#a1161b' );
			if ( isset( $labels[ $s ] ) ) {
				echo '<span style="display:inline-block;padding:2px 8px;border-radius:2px;color:#fff;background:' . esc_attr( $colors[ $s ] ) . '">' . esc_html( $labels[ $s ] ) . '</span>';
			}
			break;
	}
}, 10, 2 );

add_action( 'restrict_manage_posts', function ( $post_type ) {
	if ( BMPC_MEMBER_TYPE !== $post_type ) { return; }
	$cur = isset( $_GET['bmpc_status'] ) ? sanitize_key( $_GET['bmpc_status'] ) : '';
	echo '<select name="bmpc_status"><option value="">সব অবস্থা</option>';
	foreach ( bmpc_member_statuses() as $k => $label ) {
		echo '<option value="' . esc_attr( $k ) . '"' . selected( $cur, $k, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
} );

add_action( 'pre_get_posts', function ( $q ) {
	if ( ! is_admin() || ! $q->is_main_query() || BMPC_MEMBER_TYPE !== $q->get( 'post_type' ) ) { return; }
	$s = isset( $_GET['bmpc_status'] ) ? sanitize_key( $_GET['bmpc_status'] ) : '';
	if ( $s && isset( bmpc_member_statuses()[ $s ] ) ) {
		$q->set( 'meta_query', array( array( 'key' => 'status', 'value' => $s ) ) );
	}
} );

/* ------------------------------------------------------------------ */
/* 5. Public directory: [bmpc_members]                                 */
/* ------------------------------------------------------------------ */
add_shortcode( 'bmpc_members', 'bmpc_members_directory' );

function bmpc_members_directory() {
	$get = function ( $key ) { return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; }; // phpcs:ignore -- public read-only filters
	$q      = $get( 'q' );
	$div    = $get( 'division' );
	$dist   = $get( 'district' );
	$parent = $get( 'parent' );   // পিতা | মাতা
	$letter = $get( 'letter' );
	$sort   = $get( 'sort' );
	$page   = max( 1, absint( $get( 'pg' ) ) );
	$sorts  = array( 'name' => 'নাম (অ–হ)', 'name_desc' => 'নাম (হ–অ)', 'district' => 'জেলা অনুযায়ী', 'new' => 'নতুন সদস্য আগে', 'old' => 'পুরনো সদস্য আগে' );
	if ( ! isset( $sorts[ $sort ] ) ) { $sort = 'name'; }
	if ( ! in_array( $parent, array( 'পিতা', 'মাতা' ), true ) ) { $parent = ''; }

	// Values that exist among public members, for the filter menus and the letter bar.
	global $wpdb;
	$facet = function ( $key, $where_extra = '', $args = array() ) use ( $wpdb ) {
		$sql = "SELECT DISTINCT f.meta_value FROM {$wpdb->postmeta} f
			JOIN {$wpdb->postmeta} s ON s.post_id = f.post_id AND s.meta_key = 'status' AND s.meta_value = 'approved'
			JOIN {$wpdb->postmeta} v ON v.post_id = f.post_id AND v.meta_key = 'show_in_directory' AND v.meta_value = '1'
			JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = %s AND p.post_status = 'publish'
			{$where_extra}
			WHERE f.meta_key = %s AND f.meta_value <> '' ORDER BY f.meta_value";
		return $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( BMPC_MEMBER_TYPE ), $args, array( $key ) ) ) ); // phpcs:ignore
	};
	$divisions = $facet( 'division' );
	$districts = $div
		? $facet( 'district', "JOIN {$wpdb->postmeta} dv ON dv.post_id = f.post_id AND dv.meta_key = 'division' AND dv.meta_value = %s", array( $div ) )
		: $facet( 'district' );
	$letters = $facet( '_bmpc_initial' );
	$alpha   = preg_split( '//u', 'অআইঈউঊঋএঐওঔকখগঘঙচছজঝঞটঠডড়ঢঢ়ণতথদধনপফবভমযয়রলশষসহ', -1, PREG_SPLIT_NO_EMPTY );
	usort( $letters, function ( $a, $b ) use ( $alpha ) {
		$x = array_search( $a, $alpha, true ); $y = array_search( $b, $alpha, true );
		$x = false === $x ? 1000 + ord( $a ) : $x; $y = false === $y ? 1000 + ord( $b ) : $y;
		return $x <=> $y;
	} );
	if ( $dist && ! in_array( $dist, $districts, true ) ) { $dist = ''; } // district from another division

	$meta = array(
		'relation' => 'AND',
		array( 'key' => 'status', 'value' => 'approved' ),
		array( 'key' => 'show_in_directory', 'value' => '1' ),
		'by_name' => array( 'key' => '_bmpc_name_sort', 'compare' => 'EXISTS' ),
	);
	if ( $div )    { $meta[] = array( 'key' => 'division', 'value' => $div ); }
	if ( $dist )   { $meta['by_district'] = array( 'key' => 'district', 'value' => $dist ); }
	if ( $parent ) { $meta[] = array( 'key' => 'parent_relation', 'value' => $parent, 'compare' => 'LIKE' ); }
	if ( $letter ) { $meta[] = array( 'key' => '_bmpc_initial', 'value' => $letter ); }
	if ( $q ) {
		$meta[] = array( 'relation' => 'OR',
			array( 'key' => 'name_bn', 'value' => $q, 'compare' => 'LIKE' ),
			array( 'key' => 'name_en', 'value' => $q, 'compare' => 'LIKE' ),
			array( 'key' => 'parent_name', 'value' => $q, 'compare' => 'LIKE' ),
		);
	}
	if ( 'district' === $sort && ! $dist ) { $meta['by_district'] = array( 'key' => 'district', 'compare' => 'EXISTS' ); }
	$orderby = array(
		'name'      => array( 'by_name' => 'ASC' ),
		'name_desc' => array( 'by_name' => 'DESC' ),
		'district'  => array( 'by_district' => 'ASC', 'by_name' => 'ASC' ),
		'new'       => array( 'date' => 'DESC' ),
		'old'       => array( 'date' => 'ASC' ),
	)[ $sort ];
	$res = new WP_Query( array(
		'post_type' => BMPC_MEMBER_TYPE, 'post_status' => 'publish', 'posts_per_page' => 50, 'paged' => $page,
		'meta_query' => $meta, 'orderby' => $orderby,
	) );

	$self    = get_permalink();
	$state   = array_filter( array( 'q' => $q, 'division' => $div, 'district' => $dist, 'parent' => $parent, 'letter' => $letter, 'sort' => 'name' === $sort ? '' : $sort ) );
	$link    = function ( $changes ) use ( $state, $self ) { return add_query_arg( array_filter( array_merge( $state, $changes ) ), $self ); };
	$active  = (bool) ( $q || $div || $dist || $parent || $letter );
	ob_start();
	?>
	<form class="mdir-search" method="get" action="<?php echo esc_url( $self ); ?>" role="search">
		<label class="mdir-field mdir-q"><span>নাম বা বীর মুক্তিযোদ্ধার নাম</span>
			<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="যেমন: রফিকুল"></label>
		<label class="mdir-field"><span>বিভাগ</span>
			<select name="division" onchange="this.form.district.value='';this.form.submit()"><option value="">সব বিভাগ</option>
			<?php foreach ( $divisions as $d ) : ?><option<?php selected( $div, $d ); ?>><?php echo esc_html( $d ); ?></option><?php endforeach; ?>
			</select></label>
		<label class="mdir-field"><span>জেলা</span>
			<select name="district"><option value="">সব জেলা</option>
			<?php foreach ( $districts as $d ) : ?><option<?php selected( $dist, $d ); ?>><?php echo esc_html( $d ); ?></option><?php endforeach; ?>
			</select></label>
		<label class="mdir-field"><span>বীর মুক্তিযোদ্ধা</span>
			<select name="parent"><option value="">পিতা ও মাতা</option>
			<option value="পিতা"<?php selected( $parent, 'পিতা' ); ?>>পিতা</option><option value="মাতা"<?php selected( $parent, 'মাতা' ); ?>>মাতা</option>
			</select></label>
		<?php if ( $letter ) : ?><input type="hidden" name="letter" value="<?php echo esc_attr( $letter ); ?>"><?php endif; ?>
		<?php if ( 'name' !== $sort ) : ?><input type="hidden" name="sort" value="<?php echo esc_attr( $sort ); ?>"><?php endif; ?>
		<button class="btn btn-green" type="submit">খুঁজুন</button>
	</form>

	<?php if ( $letters ) : ?>
	<nav class="mdir-letters" aria-label="নামের প্রথম অক্ষর">
		<a href="<?php echo esc_url( $link( array( 'letter' => '', 'pg' => '' ) ) ); ?>"<?php echo $letter ? '' : ' aria-current="true"'; ?>>সব</a>
		<?php foreach ( $letters as $l ) : ?>
			<a href="<?php echo esc_url( $link( array( 'letter' => $l, 'pg' => '' ) ) ); ?>"<?php echo $letter === $l ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $l ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php endif; ?>

	<div class="mdir-bar">
		<p class="mdir-count" role="status"><?php echo esc_html( bmpc_bn_num( (string) $res->found_posts ) ); ?> জন সদস্য<?php if ( $active ) : ?> · <a href="<?php echo esc_url( $self ); ?>">সব ফিল্টার মুছুন</a><?php endif; ?></p>
		<form class="mdir-sort" method="get" action="<?php echo esc_url( $self ); ?>">
			<?php foreach ( array_diff_key( $state, array( 'sort' => 1 ) ) as $k => $v ) : ?><input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>"><?php endforeach; ?>
			<label><span>সাজান</span>
				<select name="sort" onchange="this.form.submit()">
				<?php foreach ( $sorts as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>"<?php selected( $sort, $k ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
				</select></label>
			<noscript><button class="btn btn-line" type="submit">সাজান</button></noscript>
		</form>
	</div>

	<?php if ( $res->have_posts() ) : ?>
		<ol class="mlist">
			<li class="mlist-head" aria-hidden="true"><span>নাম</span><span>বীর মুক্তিযোদ্ধা পিতা/মাতা</span><span>জেলা</span></li>
		<?php while ( $res->have_posts() ) : $res->the_post();
			$id  = get_the_ID();
			$rel = bmpc_parent_label( (string) bmpc_member_get( $id, 'parent_relation' ) );
			$pn  = (string) bmpc_member_get( $id, 'parent_name' );
			$d   = (string) bmpc_member_get( $id, 'district' );
			?>
			<li class="mrow">
				<a class="mrow-name" href="<?php echo esc_url( bmpc_member_url( $id ) ); ?>"><?php the_title(); ?></a>
				<span class="mrow-parent"><?php if ( $pn ) : ?><small class="lbl"><?php echo esc_html( $rel ); ?></small><?php echo esc_html( $pn ); ?><?php $rw = false !== mb_strpos( $rel, 'মাতা' ) && false === mb_strpos( $rel, 'পিতা' ) ? 'মাতা' : ( false !== mb_strpos( $rel, 'পিতা' ) && false === mb_strpos( $rel, 'মাতা' ) ? 'পিতা' : '' ); if ( $rw ) : ?> <small class="rw">(<?php echo esc_html( $rw ); ?>)</small><?php endif; endif; ?></span>
				<span class="mrow-dist"><?php echo esc_html( $d ); ?></span>
			</li>
		<?php endwhile; wp_reset_postdata(); ?>
		</ol>
		<?php
		$pages = (int) $res->max_num_pages;
		if ( $pages > 1 ) :
			// Windowed: ‹ ১ … ৪ ৫ ৬ … ৮০ ›, so thousands of members still give a short bar.
			$show = array_unique( array_filter( array( 1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages ), function ( $n ) use ( $pages ) { return $n >= 1 && $n <= $pages; } ) );
			sort( $show );
			$pg_url = function ( $n ) use ( $link ) { return $link( array( 'pg' => $n > 1 ? $n : '' ) ); };
			?>
			<nav class="mdir-pages" aria-label="পাতা">
				<?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( $pg_url( $page - 1 ) ); ?>" rel="prev" aria-label="আগের পাতা">‹<span> আগের</span></a><?php endif; ?>
				<?php $prev = 0; foreach ( $show as $i ) :
					if ( $i - $prev > 1 ) : ?><span class="gap" aria-hidden="true">…</span><?php endif;
					if ( $i === $page ) : ?><span aria-current="page"><?php echo esc_html( bmpc_bn_num( (string) $i ) ); ?></span>
					<?php else : ?><a href="<?php echo esc_url( $pg_url( $i ) ); ?>"<?php echo 2 === abs( $i - $page ) && 1 !== $i && $pages !== $i ? ' class="far"' : ''; ?>><?php echo esc_html( bmpc_bn_num( (string) $i ) ); ?></a><?php endif;
					$prev = $i;
				endforeach; ?>
				<?php if ( $page < $pages ) : ?><a href="<?php echo esc_url( $pg_url( $page + 1 ) ); ?>" rel="next" aria-label="পরের পাতা"><span>পরের </span>›</a><?php endif; ?>
			</nav>
		<?php endif; ?>
	<?php elseif ( $active ) : ?>
		<div class="mdir-empty"><b>এই খোঁজে কোনো সদস্য পাওয়া যায়নি</b><p>অন্য নাম, অক্ষর বা জেলা দিয়ে খুঁজে দেখুন।</p>
			<a class="btn btn-line" href="<?php echo esc_url( $self ); ?>">সব সদস্য দেখুন</a></div>
	<?php else : ?>
		<div class="mdir-empty"><b>সদস্য তালিকা শিগগিরই প্রকাশ হবে</b><p>যাচাই শেষে অনুমোদিত সদস্যদের নাম এখানে দেখা যাবে।</p>
			<a class="btn btn-green" href="<?php echo esc_url( bmpc_page_url( 'join' ) ); ?>">সদস্য হোন</a></div>
	<?php endif;
	return ob_get_clean();
}

/* ------------------------------------------------------------------ */
/* 6. Public profile page: /members/<id>/                              */
/*    Same public details as the card (name, photo, district, parent), */
/*    plus member number. Only approved members shown in the list.     */
/* ------------------------------------------------------------------ */
add_action( 'init', function () {
	add_rewrite_rule( '^members/([0-9]+)/?$', 'index.php?pagename=members&bmpc_member=$matches[1]', 'top' );
	if ( get_option( 'bmpc_rewrite_ver' ) !== BMPC_VER ) { // new theme version: refresh the rules once
		flush_rewrite_rules( false );
		update_option( 'bmpc_rewrite_ver', BMPC_VER, false );
	}
} );
add_filter( 'query_vars', function ( $vars ) { $vars[] = 'bmpc_member'; return $vars; } );

/** Is this post a member whose profile may be shown to the public? */
function bmpc_member_is_public( $id ) {
	return $id && BMPC_MEMBER_TYPE === get_post_type( $id ) && 'publish' === get_post_status( $id )
		&& 'approved' === bmpc_member_get( $id, 'status' ) && (bool) bmpc_member_get( $id, 'show_in_directory' );
}

/** "বীর মুক্তিযোদ্ধা পিতা" whether the stored relation is "পিতা" or already the full phrase. */
function bmpc_parent_label( $rel ) {
	$rel = trim( (string) $rel );
	if ( '' === $rel ) { return 'বীর মুক্তিযোদ্ধা পিতা/মাতা'; }
	return false !== mb_strpos( $rel, 'মুক্তিযোদ্ধা' ) ? $rel : 'বীর মুক্তিযোদ্ধা ' . $rel;
}

function bmpc_member_url( $id ) {
	return trailingslashit( bmpc_page_url( 'members' ) ) . (int) $id . '/';
}

/** The member on the current profile request, or 0. */
function bmpc_current_member() {
	$id = absint( get_query_var( 'bmpc_member' ) );
	return bmpc_member_is_public( $id ) ? $id : 0;
}

add_action( 'template_redirect', function () {
	if ( '' === get_query_var( 'bmpc_member' ) || bmpc_current_member() ) { return; }
	global $wp_query;
	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}, 1 );
add_filter( 'redirect_canonical', function ( $url ) { return get_query_var( 'bmpc_member' ) ? false : $url; } );

// Title, description and canonical for profiles (core + Rank Math).
add_filter( 'pre_get_document_title', function ( $title ) {
	$id = bmpc_current_member();
	return $id ? get_the_title( $id ) . ' – সদস্য | BMPC' : $title;
}, 20 );
add_filter( 'rank_math/frontend/title', function ( $title ) {
	$id = bmpc_current_member();
	return $id ? get_the_title( $id ) . ' – সদস্য | BMPC' : $title;
} );
function bmpc_member_summary( $id ) {
	$pn  = (string) bmpc_member_get( $id, 'parent_name' );
	$rel = (string) bmpc_member_get( $id, 'parent_relation' );
	$d   = (string) bmpc_member_get( $id, 'district' );
	return trim( get_the_title( $id ) . ( $d ? ', ' . $d : '' ) . '। ' . ( $pn ? bmpc_parent_label( $rel ) . ' ' . $pn . '।' : '' ) );
}
add_filter( 'rank_math/frontend/description', function ( $d ) { $id = bmpc_current_member(); return $id ? bmpc_member_summary( $id ) : $d; } );
add_filter( 'rank_math/frontend/canonical', function ( $u ) { $id = bmpc_current_member(); return $id ? bmpc_member_url( $id ) : $u; } );
add_filter( 'rank_math/opengraph/url', function ( $u ) { $id = bmpc_current_member(); return $id ? bmpc_member_url( $id ) : $u; } );
add_filter( 'get_canonical_url', function ( $u ) { $id = bmpc_current_member(); return $id ? bmpc_member_url( $id ) : $u; } );
// Yoast SEO (used on bmpc.bd): title, description, canonical, sharing card and schema.
$bmpc_title = function ( $t ) { $id = bmpc_current_member(); return $id ? get_the_title( $id ) . ' – সদস্য | BMPC' : $t; };
$bmpc_desc  = function ( $d ) { $id = bmpc_current_member(); return $id ? bmpc_member_summary( $id ) : $d; };
$bmpc_url   = function ( $u ) { $id = bmpc_current_member(); return $id ? bmpc_member_url( $id ) : $u; };
foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title' ) as $f ) { add_filter( $f, $bmpc_title, 20 ); }
foreach ( array( 'wpseo_metadesc', 'wpseo_opengraph_desc', 'wpseo_twitter_description' ) as $f ) { add_filter( $f, $bmpc_desc, 20 ); }
foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url' ) as $f ) { add_filter( $f, $bmpc_url, 20 ); }
add_action( 'wpseo_add_opengraph_images', function ( $images ) {
	$id = bmpc_current_member();
	if ( $id && has_post_thumbnail( $id ) && is_object( $images ) && method_exists( $images, 'add_image_by_id' ) ) { $images->add_image_by_id( get_post_thumbnail_id( $id ) ); }
} );
add_filter( 'wpseo_schema_webpage', function ( $piece ) {
	$id = bmpc_current_member();
	if ( ! $id ) { return $piece; }
	$url = bmpc_member_url( $id );
	$piece['@id'] = $url; $piece['url'] = $url; $piece['name'] = get_the_title( $id );
	unset( $piece['breadcrumb'], $piece['potentialAction'] );
	return $piece;
} );
add_filter( 'wpseo_schema_graph_pieces', function ( $pieces ) {
	return bmpc_current_member() ? array_filter( $pieces, function ( $p ) { return ! ( $p instanceof \Yoast\WP\SEO\Generators\Schema\Breadcrumb ); } ) : $pieces;
}, 20 );
add_action( 'wp', function () { if ( bmpc_current_member() ) { remove_action( 'wp_head', 'wp_oembed_add_discovery_links' ); } } );

// Member profiles hold private people's names and their parents' names: visible on the site, kept out of search results.
add_filter( 'wpseo_robots', function ( $robots ) { return bmpc_current_member() ? 'noindex, follow' : $robots; } );
add_filter( 'wpseo_robots_array', function ( $robots ) {
	if ( bmpc_current_member() ) { $robots['index'] = 'noindex'; $robots['follow'] = 'follow'; }
	return $robots;
} );

/** Profile markup (called from page-members.php). */
function bmpc_member_profile( $id ) {
	$pn   = (string) bmpc_member_get( $id, 'parent_name' );
	$rel  = (string) bmpc_member_get( $id, 'parent_relation' );
	$d    = (string) bmpc_member_get( $id, 'district' );
	$dv   = (string) bmpc_member_get( $id, 'division' );
	$no   = (string) bmpc_member_get( $id, 'member_no' );
	$ini  = (string) get_post_meta( $id, '_bmpc_initial', true );
	$list = bmpc_page_url( 'members' );
	ob_start();
	?>
	<article class="mprof">
		<div class="mprof-photo"><?php
		if ( has_post_thumbnail( $id ) ) {
			echo get_the_post_thumbnail( $id, 'large', array( 'alt' => get_the_title( $id ), 'fetchpriority' => 'high', 'loading' => 'eager', 'sizes' => '(max-width: 760px) 100vw, 380px' ) );
		} else {
			echo '<span aria-hidden="true">' . esc_html( $ini ? $ini : mb_substr( get_the_title( $id ), 0, 1 ) ) . '</span>';
		}
		?></div>
		<div class="mprof-info">
			<dl>
				<?php if ( $pn ) : ?><div class="mprof-parent"><dt><?php echo esc_html( bmpc_parent_label( $rel ) ); ?></dt><dd><?php echo esc_html( $pn ); ?></dd></div><?php endif; ?>
				<?php if ( $d ) : ?><div><dt>জেলা</dt><dd><?php echo esc_html( $d . ( $dv ? ', ' . $dv . ' বিভাগ' : '' ) ); ?></dd></div><?php endif; ?>
				<?php if ( $no ) : ?><div><dt>সদস্য নম্বর</dt><dd class="mprof-no"><?php echo esc_html( $no ); ?></dd></div><?php endif; ?>
			</dl>
			<p class="mprof-note">বাংলাদেশ মুক্তিযোদ্ধা প্রজন্ম কাউন্সিলের যাচাইকৃত সদস্য।</p>
			<div class="mprof-actions">
				<a class="btn btn-line" href="<?php echo esc_url( $list ); ?>">সদস্য তালিকায় ফিরুন</a>
				<?php if ( $d ) : ?><a class="btn btn-line" href="<?php echo esc_url( add_query_arg( 'district', $d, $list ) ); ?>"><?php echo esc_html( $d ); ?> জেলার সদস্য</a><?php endif; ?>
			</div>
		</div>
	</article>
	<?php
	return ob_get_clean();
}
