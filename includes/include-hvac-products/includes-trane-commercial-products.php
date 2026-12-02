<?php
/* Battle Plan Web Design - Add & Remove Trane Commercial Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-trane-commercial-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/




/* PRODUCT OVERVIEW
[product-overview type="trane commercial heaters"]
*/

add_action( 'wp_loaded', 'add_trane_commercial_products', 10 );
function add_trane_commercial_products() {

	$brand = "trane-commercial"; // lowercase
	$productImgAlt = "Trane Commercial Heating & Cooling Product";

	$removeProducts = array('');



	$addProducts = array (

	// Rooftop Units
	array(
		'post_title'   => 'Trane Precedent 10-Ton Gas/Electric Rooftop Unit',
		'post_content' => '<span class="descriptionText">This Trane Precedent package combines gas heat and electric cooling for commercial buildings with three-phase service.</span>

<p>This configuration comes with an economizer. Staged heating and cooling allow the unit to adjust output as the building’s demand changes.</p>

<ul>
<li><strong>Model:</strong> YSK120A3S0H0002</li>
<li>10 tons nominal cooling</li>
<li>208/230 V three-phase</li>
<li>Two-stage heating</li>
<li>Three-stage cooling</li>
<li>Factory economizer configuration</li>
<li>R-454B refrigerant</li>
</ul>',
		'post_excerpt' => 'This Trane Precedent package combines gas heat and electric cooling for commercial buildings with three-phase service.',
		'post_type'    => 'products',
		'menu_order'   => 1000,
		'tax_input'    => array( 'product-brand' => 'trane', 'product-type' => 'commercial-rooftops' ),
		'meta_input'   => array( 'brochure' => 'https://www.ferguson.com/product/trane-10-ton---packaged-gas%2Felectric-system-%28w%2F-economizer%29---two-stage-heating---three-stage-cooling---r-454b---208%2F230%2F3-tysk120a3s0h0002/11536264.html' ),
		'image_name'   => 'trane-comm01.webp',
	),

);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>