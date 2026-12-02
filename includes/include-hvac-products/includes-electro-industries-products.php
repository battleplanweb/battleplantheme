<?php
/* Battle Plan Web Design - Add & Remove Electro Industries Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-electro-industries-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="electro industries heaters"]
*/


add_action( 'wp_loaded', 'add_electro_industries_products', 10 );
function add_electro_industries_products() {

	$brand = "electro-industries"; // lowercase
	$productImgAlt = "Electro Industries Heating Product";
	$removeImages = array();
	$removeProducts = array();


	$addProducts = array (


	// Heaters
	array(
			'post_title'   => 'Electro Industries WarmFlo Select 20 kW Plenum Heater',
			'post_content' => '<span class="descriptionText">The WarmFlo Select adds electric heat to a compatible upflow furnace system using the existing ductwork.</span>

			<p>This model fits a 15-inch-wide opening configuration and is designed for the single-stage heat pump or air conditioning configuration in the WarmFlo Select lineup.</p>

			<ul>
				<li><strong>Model:</strong> EM-WU204S5-SL1</li>
				<li>20 kW at 240 V</li>
				<li>Approximately 68,000 BTU/h</li>
				<li>Upflow configuration</li>
				<li>15-inch model width</li>
				<li>Digital WarmFlo controls</li>
			</ul>',
			'post_excerpt' => 'The WarmFlo Select adds electric heat to a compatible upflow furnace system using the existing ductwork.',
			'post_type'    => 'products',
			'menu_order'   => 3000,
			'tax_input'    => array( 'product-brand' => 'electro-industries', 'product-type' => 'plenum-heaters', 'product-class' => 'good' ),
			'meta_input'   => array( 'brochure' => 'https://assets-f02205d260.cdn.insitecloud.net/6cdd11929563aec/WarmFlo%20Select%20Literature%20Sheet.pdf' ),
			'image_name'   => 'electro-industries-1.webp',
		),


	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>