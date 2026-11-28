<?php
/** সদস্য তালিকা (/members/): approved members only. header.php/footer.php supply <main>. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
get_header();
?>
<section class="hero phero"><div class="wrap"><div style="display:grid;gap:14px">
	<nav class="crumbs" aria-label="অবস্থান"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">হোম</a><span aria-hidden="true">/</span><span>সদস্য তালিকা</span></nav>
	<h1>সদস্য তালিকা</h1>
	<p class="lede">যাচাই শেষে অনুমোদিত বীর মুক্তিযোদ্ধার সন্তান ও প্রজন্মের তালিকা।</p>
</div></div></section>
<section class="mdir"><div class="wrap">
	<?php echo do_shortcode( '[bmpc_members]' ); // phpcs:ignore -- shortcode escapes its own output ?>
</div></section>
<?php
get_footer();
