<?php
/* Battle Plan Web Design - Add & Remove NTI Products */

/*  ADD TO FUNCTIONS-SITE
if ( get_option('bp_product_upload_2026_12_24') != "completed" ) :
 	require_once get_template_directory().'/includes/include-hvac-products/includes-nti-products.php';
	updateOption( 'bp_product_upload_2026_12_24', 'completed', false );
endif;
*/

/* PRODUCT OVERVIEW
[product-overview type="nti heaters"]
*/


add_action( 'wp_loaded', 'add_nti_products', 10 );
function add_nti_products() {

	$brand = "nti"; // lowercase
	$productImgAlt = "NTI Heating Product";
	$removeImages = array('');
	$removeProducts = array('');


	$addProducts = array (


	// Heaters
	array(
			'post_title'   => 'NTI FTVN085 96% AFUE Condensing Gas Boiler',
			'post_content' => '<span class="descriptionText">The NTI FTVN085 supplies hot water for a hydronic space-heating system and is rated at 96% AFUE.</span>

		<p>Its condensing design recovers additional heat from combustion gases. This 85,000 BTU/h-class model serves residential hot-water heating applications.</p>

		<ul>
			<li><strong>Model:</strong> FTVN085</li>
			<li>96% AFUE</li>
			<li>85,000 BTU/h input class</li>
			<li>Condensing gas boiler</li>
			<li>Hydronic space heating</li>
			<li>ENERGY STAR certified</li>
		</ul>',
				'post_excerpt' => 'The NTI FTVN085 supplies hot water for a hydronic space-heating system and is rated at 96% AFUE.',
				'post_type'    => 'products',
				'menu_order'   => 2000,
				'tax_input'    => array( 'product-brand' => 'nti', 'product-type' => 'heaters', 'product-class' => 'best' ),
				'meta_input'   => array( 'brochure' => 'https://cdn.designair.com/Resources/NTIBoilers_00050_INST.pdf' ),
				'image_name'   => 'nti-1.webp',
		),
	);

	require_once get_template_directory().'/includes/include-hvac-products/includes-product-uploader.php';
}
?>