<?php
/* Battle Plan Web Design - Add & Remove GREE Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
	require_once get_template_directory().'/includes/include-hvac-products/includes-gree-products.php';
    updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="electro-industries heaters"]
*/


add_action( 'wp_loaded', 'add_gree_products', 10 );
function add_gree_products() {

	$brand = "gree"; // lowercase
	$productImgAlt = "GREE Heating and Cooling Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Ductless Mini-split
	array(
			'post_title'   => 'GREE Zeno 18,000 BTU Single-Zone Mini-Split',
			'post_content' => '<span class="descriptionText">The GREE Zeno heats and cools one room or open area with a wall-mounted indoor unit and a compact outdoor heat pump.</span>

		<p>This 230 V single-zone system is rated at 18.0 SEER2. It can provide ductless comfort for spaces such as an addition or finished room.</p>

		<ul>
			<li><strong>Model:</strong> WZEN18HPJ132</li>
			<li>18,000 BTU/h nominal cooling</li>
			<li>18.0 SEER2</li>
			<li>R-32 refrigerant</li>
			<li>Wall-mounted indoor unit</li>
			<li>Manufacturer-listed heating operation down to −13°F</li>
		</ul>',
			'post_excerpt' => 'The GREE Zeno heats and cools one room or open area with a wall-mounted indoor unit and a compact outdoor heat pump.',
			'post_type'    => 'products',
			'menu_order'   => 5000,
			'tax_input'    => array( 'product-brand' => 'gree', 'product-type' => 'mini-splits', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://www.greecomfort.com/assets/our-products/zeno-r32/documents/zeno-r32-submittal-18mbh-230v-a.pdf' ),
			'image_name'   => 'gree-1.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>