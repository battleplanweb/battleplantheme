<?php
/* Battle Plan Web Design - Add & Remove Navien Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-navien-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="navien heaters"]
*/


add_action( 'wp_loaded', 'add_navien_products', 10 );
function add_navien_products() {

	$brand = "navien"; // lowercase
	$productImgAlt = "Navien Heating Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Heaters
	array(
			'post_title'   => 'Navien NCB-250/150H Condensing Combi Boiler',
			'post_content' => '<span class="descriptionText">The Navien NCB-250/150H combines hydronic space heating and on-demand domestic hot water in a single wall-mounted cabinet.</span>

		<p>It delivers up to 138,000 BTU/h of space-heating output. Domestic hot-water flow is rated at 5.6 gallons per minute at a 67°F temperature rise.</p>

		<ul>
			<li><strong>Model:</strong> NCB-250/150H</li>
			<li>95% AFUE for space heating</li>
			<li>138,000 BTU/h space-heating capacity</li>
			<li>5.6 GPM domestic hot water at a 67°F rise</li>
			<li>Stainless steel heat exchangers</li>
			<li>ENERGY STAR certified</li>
		</ul>',
			'post_excerpt' => 'The Navien NCB-250/150H combines hydronic space heating and on-demand domestic hot water in a single wall-mounted cabinet.',
			'post_type'    => 'products',
			'menu_order'   => 2000,
			'tax_input'    => array( 'product-brand' => 'navien', 'product-type' => 'heaters', 'product-class' => 'better' ),
			'meta_input'   => array( 'brochure' => 'https://www.navieninc.com/products/ncb-250-150h/downloads' ),
			'image_name'   => 'Navien1.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>