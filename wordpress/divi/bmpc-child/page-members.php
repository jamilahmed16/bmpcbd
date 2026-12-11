<?php
/** সদস্য তালিকা (/members/) and member profiles (/members/<id>/). header.php/footer.php supply <main>. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$bmpc_mid = bmpc_current_member();
get_header();
if ( $bmpc_mid ) :
	$bmpc_d = (string) bmpc_member_get( $bmpc_mid, 'district' );
	?>
<section class="hero phero"><div class="wrap"><div style="display:grid;gap:14px">
	<nav class="crumbs" aria-label="অবস্থান"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">হোম</a><span aria-hidden="true">/</span><a href="<?php echo esc_url( bmpc_page_url( 'members' ) ); ?>">সদস্য তালিকা</a><span aria-hidden="true">/</span><span><?php echo esc_html( get_the_title( $bmpc_mid ) ); ?></span></nav>
	<h1><?php echo esc_html( get_the_title( $bmpc_mid ) ); ?></h1>
	<?php if ( $bmpc_d ) : ?><p class="lede"><?php echo esc_html( $bmpc_d ); ?></p><?php endif; ?>
</div></div></section>
<section class="mdir"><div class="wrap">
	<?php echo bmpc_member_profile( $bmpc_mid ); // phpcs:ignore -- escaped inside ?>
</div></section>
<?php else : ?>
<section class="hero phero"><div class="wrap"><div style="display:grid;gap:14px">
	<nav class="crumbs" aria-label="অবস্থান"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">হোম</a><span aria-hidden="true">/</span><span>সদস্য তালিকা</span></nav>
	<h1>সদস্য তালিকা</h1>
	<p class="lede">যাচাই শেষে অনুমোদিত বীর মুক্তিযোদ্ধার সন্তান ও প্রজন্মের তালিকা।</p>
</div></div></section>
<section class="mdir"><div class="wrap">
	<?php echo do_shortcode( '[bmpc_members]' ); // phpcs:ignore -- shortcode escapes its own output ?>
</div></section>
<?php
endif;
get_footer();
