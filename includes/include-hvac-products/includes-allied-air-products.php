<?php
/* Battle Plan Web Design - Add & Remove Allied Air Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-allied-air-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="allied air heaters"]
*/


add_action( 'wp_loaded', 'add_allied_air_products', 10 );
function add_allied_air_products() {

	$brand = "allied-air"; // lowercase
	$productImgAlt = "Allied Commercial Heating and Cooling Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Heaters
	array(
		'post_title'   => 'Allied Commercial Z-Series 5-Ton Gas/Electric Rooftop Unit',
		'post_content' => '<span class="descriptionText">This Allied Commercial Z-Series package combines gas heating and electric cooling in one 5-ton rooftop cabinet.</span>

		<p>The GC874 catalog configuration is a single-phase unit with staged gas heat, designed for light commercial applications with compatible rooftop ductwork and curb arrangements.</p>

		<ul>
		<li><strong>Model:</strong> ZGD060S5EX</li>
		<li>5 tons nominal cooling</li>
		<li>150,000 BTU/h gas heat input class</li>
		<li>208/230 V single-phase</li>
		<li>R-454B refrigerant</li>
		<li>Catalog reference GC874</li>
		</ul>',
				'post_excerpt' => 'This Allied Commercial Z-Series package combines gas heating and electric cooling in one 5-ton rooftop cabinet.',
		'post_type'    => 'products',
		'menu_order'   => 7000,
		'tax_input'    => array( 'product-brand' => 'allied-air', 'product-type' => 'commercial-rtus' ),
		'meta_input'   => array( 'brochure' => 'https://s7d9.scene7.com/is/content/AlliedAir/ALLIEDCOMMERCIAL_ZSERIES_LOWGWP_PRODUCTBROCHUREpdf' ),
		'image_name'   => 'AlliedAir01.webp',
	),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>