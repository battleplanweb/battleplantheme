<?php
/* Battle Plan Web Design - Add & Remove Modine Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-modine-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="modine heaters"]
*/


add_action( 'wp_loaded', 'add_modine_products', 10 );
function add_modine_products() {

	$brand = "modine"; // lowercase
	$productImgAlt = "Modine Heaters";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Heaters
	array(
			'post_title'   => 'Modine Hot Dawg 60,000 BTU Gas Unit Heater',
			'post_content' => '<span class="descriptionText">The Modine Hot Dawg HD60 is a compact, power-vented gas heater for garages, workshops, and similar spaces.</span>

		<p>The listed size has a 60,000 BTU/h input. The broader Hot Dawg HD family offers other sizes from 30,000 to 125,000 BTU/h.</p>

		<ul>
			<li><strong>Model:</strong> HD60A</li>
			<li>60,000 BTU/h input class</li>
			<li>Power-vented gas heat</li>
			<li>Suspended mounting</li>
			<li>Hot Dawg HD series</li>
			<li>Fuel configuration depends on complete order code</li>
		</ul>',
					'post_excerpt' => 'The Modine Hot Dawg HD60 is a compact, power-vented gas heater for garages, workshops, and similar spaces.',
			'post_type'    => 'products',
			'menu_order'   => 2000,
			'tax_input'    => array( 'product-brand' => 'modine', 'product-type' => 'unit-heaters' ),
			'meta_input'   => array( 'brochure' => 'https://www.modinehvac.com/all-products/gas-fired-unit-heaters/hot-dawg-power-vented-gas-fired-unit-heater-hd-hdb/' ),
			'image_name'   => 'modine1.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>