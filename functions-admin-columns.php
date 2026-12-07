<?php
/* Battle Plan Web Design Functions: Admin Columns */


/*--------------------------------------------------------------
# Disable ACP Storage (optional if still installed)
--------------------------------------------------------------*/
add_filter('acp/storage_model/use_database', '__return_false');
add_filter('acp/storage/file/directory', function(){
	return get_template_directory() . '/acp-settings';
});


/*--------------------------------------------------------------
# Remove Yoast Columns
--------------------------------------------------------------*/
add_filter('manage_page_posts_columns', function($columns){

	foreach($columns as $key => $value)
		if(strpos($key, 'wpseo') === 0)
			unset($columns[$key]);

	return $columns;

}, 999);


/*--------------------------------------------------------------
# Handle Sorting By URL Var
--------------------------------------------------------------*/
add_filter('request', function($vars){
	if (!is_admin()) return $vars;

	if (!empty($vars['orderby'])) {

		switch ($vars['orderby']) {

			case 'bp-title':
				$vars['orderby'] = 'title';
				break;

			case 'bp-modified':
				$vars['orderby'] = 'modified';
				break;

			case 'bp-post-id':
				$vars['orderby'] = 'ID';
				break;

			case 'bp-menu_order':
				$vars['orderby'] = 'menu_order';
				break;
		}
	}

	return $vars;
});



/*--------------------------------------------------------------
# Admin Columns Engine
--------------------------------------------------------------*/
function bp_match($value, $map, $default = '') {

	if (array_key_exists($value, $map)) {

		$result = $map[$value];

		return is_callable($result)
			? $result()
			: $result;
	}

	return is_callable($default)
		? $default()
		: $default;
}

// Meta keys shown/entered as dollars (price, deposit, cost, amount)
function bp_is_money_key($meta_key) {
	return (bool) preg_match('/price|deposit|cost|amount/', (string) $meta_key);
}

function bp_render_meta($id, $cols, $col, $pt) {

	$meta_key = $cols[$col]['meta_key'];
	$value    = get_post_meta($id, $meta_key, true);

	$display_value = $value;

	if ($value && is_numeric($value) && get_post($value)) {
		$display_value = get_the_title($value);
	}

	$type = $cols[$col]['type'] ?? 'value';

	if ($type === 'date' && $value) {

		$date = null;

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
			$date = DateTime::createFromFormat('Y-m-d', $value);
		}
		elseif (preg_match('/^\d{8}$/', $value)) {
			$date = DateTime::createFromFormat('Ymd', $value);
		}

		elseif (preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
		    try {
			   $date = new DateTime($value);
		    } catch (Exception $e) {
			   $date = null;
		    }
		}

		if ($date) {
			$display_value = $date->format('F j, Y');
		}
	}

	if ($value && is_numeric($value) && bp_is_money_key($meta_key)) {
		$display_value = '$'.number_format($value,0);
	}

	if($pt === 'events' && in_array($meta_key, ['start_date', 'end_date'], true)){

		$start_date = get_post_meta($id,'start_date',true);
		$start_time = get_post_meta($id,'start_time',true);
		$time       = $meta_key === 'start_date' ? $start_time : get_post_meta($id,'end_time',true);
		$date       = $meta_key === 'start_date' ? $start_date : (get_post_meta($id,'end_date',true) ?: $start_date);

		// A malformed date used to throw out of here and take the whole Events list screen down
		try {
			$dt = new DateTime(trim($date.' '.$time));
			$display_value = $dt->format('F j, Y').($time ? '<br>'.$dt->format('g:ia') : '');
		} catch (Exception $e) {
			$display_value = trim($date.' '.$time);
		}
	}

	if($meta_key === 'testimonial_platform'){

		$logos = [
			'Google'   => get_template_directory_uri().'/common/logos/google.webp',
			'Facebook' => get_template_directory_uri().'/common/logos/facebook.webp',
		];

		if(isset($logos[$value])){
			$display_value =
				'<img src="'.$logos[$value].'" style="height:20px;width:auto;" alt="'.$value.'">';
		}
	}

	if (!empty($cols[$col]['inline_edit'])) {

		return '<span class="bp-inline-edit"
			data-post-id="'.esc_attr($id).'"
			data-meta-key="'.esc_attr($meta_key).'"
			data-raw-value="'.esc_attr($value).'"
			data-field-type="'.esc_attr($type).'"
			style="cursor:pointer; border-bottom:var(--inline-edit);"
			title="Click to edit">'.wp_kses_post($display_value ?: '—').'</span>';
	}

	return wp_kses_post($display_value);
}


function bp_menu_order_span($id, $value) {
	return '<span class="bp-inline-edit-order"
		data-post-id="'.esc_attr($id).'"
		data-raw-value="'.esc_attr((int) $value).'"
		style="cursor:pointer; border-bottom:var(--inline-edit);"
		title="Click to edit (applies to all checked rows)">'.(int) $value.'</span>';
}

// Order is click-to-edit everywhere it shows (posts, pages, every CPT), for anyone who can
// edit that post. A column can opt out with 'inline_edit' => false.
function bp_render_menu_order($id, $cols, $col) {
	$value = (int) get_post_field('menu_order', $id);
	$editable = ($cols[$col]['inline_edit'] ?? true) !== false && current_user_can('edit_post', $id);
	return $editable
		? bp_menu_order_span($id, $value)
		: $value;
}

function bp_render_taxonomy_cell($id, $taxonomy, $col, $pt, $inline_edit = false) {

	$base_url = ($pt === 'attachment')
		? admin_url('upload.php')
		: admin_url('edit.php?post_type='.$pt);

	$terms = get_the_terms($id, $taxonomy);

	if ($terms && !is_wp_error($terms)) {

		$chips = [];

		foreach ($terms as $term) {

			$filter_url = add_query_arg([$col => $term->term_id], $base_url);

			$chip = '<span class="bp-term-chip"><a href="'.esc_url($filter_url).'">'.wp_kses_post($term->name).'</a>';

			if ($inline_edit) {
				$chip .= '<button type="button" class="bp-term-remove"
					data-post-id="'.esc_attr($id).'"
					data-taxonomy="'.esc_attr($taxonomy).'"
					data-term-id="'.esc_attr($term->term_id).'"
					data-column="'.esc_attr($col).'"
					data-pt="'.esc_attr($pt).'"
					style="color:#b32d2e; cursor:pointer; border:none; background:none; padding:0 0 0 3px; font-size:14px; line-height:1; vertical-align:baseline;"
					title="Remove">×</button>';
			}

			$chip .= '</span>';

			$chips[] = $chip;
		}

		$output = implode(' ', $chips);

	} else {
		$output = '<span style="color:#999;">None</span>';
	}

	if ($inline_edit) {
		$output .= ' <button type="button" class="button-link bp-taxonomy-edit"
			data-post-id="'.esc_attr($id).'"
			data-taxonomy="'.esc_attr($taxonomy).'"
			data-column="'.esc_attr($col).'"
			data-pt="'.esc_attr($pt).'"
			style="color:#2271b1; cursor:pointer; text-decoration:none; border:none; background:none; padding:0; margin-left:5px;"
			title="Edit terms">✎</button>';
	}

	return $output;
}


/*--------------------------------------------------------------
# Attachment Details modal — taxonomy checkboxes, ID, tidy-ups
----------------------------------------------------------------
Reworks the "Attachment details" modal (media library grid view +
the editor inserter):
  - Image Categories / Image Tags render as a checkbox list (check
    to add, uncheck to remove) instead of WP's comma-separated text
    box. Saves natively via the modal's compat-field auto-save.
  - Adds an "ID:" line to the file-info block.
  - Hides core's "Required fields are marked *" notice.
Only the modal is affected; the full edit-attachment screen keeps
its standard taxonomy metaboxes.
--------------------------------------------------------------*/

// Swap the auto comma-text taxonomy inputs for a checkbox list.
add_filter('attachment_fields_to_edit', 'bp_modal_taxonomy_fields', 11, 2);
function bp_modal_taxonomy_fields($fields, $post) {

	// Skip the full edit-attachment screen — it uses standard metaboxes.
	if (function_exists('get_current_screen')) {
		$screen = get_current_screen();
		if ($screen && $screen->id === 'attachment') return $fields;
	}

	foreach (['image-categories', 'image-tags'] as $taxonomy) {
		if (!isset($fields[$taxonomy])) continue;

		$tax_obj = get_taxonomy($taxonomy);
		if (!$tax_obj) { unset($fields[$taxonomy]); continue; }

		$all      = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
		$assigned = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
		if (is_wp_error($assigned)) $assigned = [];

		$key  = 'bp_tax_' . $taxonomy;                 // custom name so core's text-save ignores it
		$base = 'attachments[' . (int) $post->ID . ']';

		$html  = '<div class="bp-modal-tax" data-tax="' . esc_attr($taxonomy) . '" data-post="' . (int) $post->ID . '" data-key="' . esc_attr($key) . '">';
		// Presence flag — lets an all-unchecked save still clear every term.
		$html .= '<input type="hidden" name="' . esc_attr($base . '[' . $key . '_present]') . '" value="1">';

		if (!is_wp_error($all) && $all) {
			foreach ($all as $term) {
				$checked = in_array($term->term_id, $assigned, true) ? ' checked' : '';
				$html .= '<label><input type="checkbox" name="' . esc_attr($base . '[' . $key . '][]') . '" value="' . esc_attr($term->term_id) . '"' . $checked . '> ' . esc_html($term->name) . '</label>';
			}
		} else {
			$html .= '<span class="bp-modal-tax-empty">' . esc_html__('No terms yet — add one below.', 'battleplan') . '</span>';
		}
		// Add-a-new-term row.
		$html .= '<div class="bp-modal-tax-add">'
			. '<input type="text" class="bp-modal-tax-new" placeholder="' . esc_attr__('Add new&hellip;', 'battleplan') . '">'
			. '<button type="button" class="button button-small bp-modal-tax-addbtn">' . esc_html__('Add', 'battleplan') . '</button>'
			. '</div>';
		$html .= '</div>';

		$fields[$taxonomy] = [
			'label' => $tax_obj->labels->name ?? ucfirst($taxonomy),
			'input' => 'html',
			'html'  => $html,
		];
	}

	return $fields;
}

// Save the checkbox selections back onto the attachment.
add_filter('attachment_fields_to_save', 'bp_modal_taxonomy_save', 10, 2);
function bp_modal_taxonomy_save($post, $attachment) {
	foreach (['image-categories', 'image-tags'] as $taxonomy) {
		$key = 'bp_tax_' . $taxonomy;
		if (!isset($attachment[$key . '_present'])) continue; // our field wasn't in this form
		$ids = isset($attachment[$key]) ? array_map('intval', (array) $attachment[$key]) : [];
		wp_set_object_terms((int) $post['ID'], $ids, $taxonomy, false);
	}
	return $post;
}

// Inject the ID line into the modal's file-info block, and hide the
// "Required fields are marked *" notice. Attaches to the media UI assets
// so it loads wherever the modal can appear (library, editor inserter).
add_action('admin_enqueue_scripts', function() {
	if (wp_script_is('media-views', 'registered')) {
		$js = <<<JS
(function(){
	if (typeof wp==='undefined' || !wp.media || !wp.media.view || !wp.media.view.Attachment || !wp.media.view.Attachment.Details) return;
	function inject(view){
		try{
			if(!view||!view.model) return;
			var id=view.model.get('id');
			if(!id) return;
			var d=view.\$el.find('.details').first();
			if(!d.length||d.find('.bp-attach-id').length) return;
			d.append('<div class="bp-attach-id"><strong>ID:</strong> '+id+'</div>');
		}catch(e){}
	}
	function wrap(ctor){
		if(!ctor||!ctor.prototype) return;
		var orig=ctor.prototype.render;
		ctor.prototype.render=function(){ orig.apply(this,arguments); inject(this); return this; };
	}
	wrap(wp.media.view.Attachment.Details);
	if(wp.media.view.Attachment.Details.TwoColumn) wrap(wp.media.view.Attachment.Details.TwoColumn);
})();
JS;
		wp_add_inline_script('media-views', $js);

		// "Add new term" support for the modal checkbox lists.
		$tax_nonce = wp_create_nonce('bp_taxonomy_edit');
		$taxjs = <<<JS
(function(){
	var NONCE='{$tax_nonce}';
	function addTerm(box){
		var input=box.querySelector('.bp-modal-tax-new');
		if(!input) return;
		var name=(input.value||'').trim();
		if(!name) return;
		var tax=box.getAttribute('data-tax'), post=box.getAttribute('data-post'), key=box.getAttribute('data-key');
		input.disabled=true;
		var body=new URLSearchParams();
		body.append('action','bp_add_taxonomy_term');
		body.append('nonce',NONCE);
		body.append('post_id',post);
		body.append('taxonomy',tax);
		body.append('name',name);
		fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString(),credentials:'same-origin'})
		.then(function(r){return r.json();}).then(function(res){
			input.disabled=false;
			if(!res||!res.success){ alert('Could not add term: '+((res&&res.data)||'error')); return; }
			var d=res.data;
			var ex=box.querySelector('input[type=checkbox][value="'+d.term_id+'"]');
			if(ex){ ex.checked=true; }
			else{
				var label=document.createElement('label');
				var cb=document.createElement('input');
				cb.type='checkbox'; cb.checked=true; cb.value=d.term_id; cb.name='attachments['+post+']['+key+'][]';
				label.appendChild(cb); label.appendChild(document.createTextNode(' '+d.name));
				var addRow=box.querySelector('.bp-modal-tax-add');
				box.insertBefore(label,addRow);
			}
			input.value=''; input.focus();
		}).catch(function(){ input.disabled=false; alert('Could not add term.'); });
	}
	document.addEventListener('click',function(e){
		var btn=e.target.closest('.bp-modal-tax-addbtn');
		if(!btn) return;
		e.preventDefault();
		var box=btn.closest('.bp-modal-tax'); if(box) addTerm(box);
	});
	document.addEventListener('keydown',function(e){
		if(e.key!=='Enter') return;
		var t=e.target;
		if(!t.classList||!t.classList.contains('bp-modal-tax-new')) return;
		e.preventDefault();
		var box=t.closest('.bp-modal-tax'); if(box) addTerm(box);
	});
	// Keep the "add new" text box from triggering WP's compat auto-save + re-render
	// (which would otherwise race the add and drop the just-created term).
	document.addEventListener('change',function(e){
		if(e.target&&e.target.classList&&e.target.classList.contains('bp-modal-tax-new')) e.stopPropagation();
	},true);
})();
JS;
		wp_add_inline_script('media-views', $taxjs);
	}

	if (wp_style_is('media-views', 'registered')) {
		$css = '.media-modal .required-field-message,.media-frame .required-field-message{display:none!important;}'
			. '.media-modal .bp-modal-tax{max-height:170px;overflow:auto;border:1px solid #dcdcde;border-radius:3px;padding:6px 8px;background:#fff;}'
			. '.media-modal .bp-modal-tax label{display:flex;align-items:center;gap:6px;margin:2px 0;cursor:pointer;}'
			. '.media-modal .bp-modal-tax label input[type=checkbox]{margin:0;flex:0 0 auto;}'
			. '.media-modal .bp-modal-tax-add{display:flex;gap:4px;margin:6px 0 0;}'
			. '.media-modal .bp-modal-tax-new{flex:1;min-width:0;margin:0;}'
			. '.media-modal .bp-attach-id{margin-top:4px;}';
		wp_add_inline_style('media-views', $css);
	}
});


/*--------------------------------------------------------------
# Admin Columns Engine
--------------------------------------------------------------*/
function bp_admin_columns($config){

	$pt   = $config['post_type'];
	$cols = $config['columns'];

	// Remember who has a config, so the default for unconfigured CPTs (below) skips them
	$GLOBALS['bp_admin_columns_types'][$pt] = true;

	/* Columns Layout */
	if($pt === 'attachment') {

		add_filter('manage_upload_columns', function($existing) use ($cols){

			$new = [
				'cb'     => $existing['cb'],
			];

			// Add your custom columns in the order you define
			foreach($cols as $key => $c){

				// If this is the native parent column,
				// use WP's original label instead
				if($key === 'bp-media_parent' && isset($existing['parent'])){
					$new['parent'] = $existing['parent'];
					continue;
				}

				$new[$key] = $c['label'] ?? ucfirst($key);
			}

			return $new;

		}, 999);



	} else {

		add_filter("manage_{$pt}_posts_columns", function($existing) use ($cols){

			$new = ['cb' => $existing['cb'] ?? ''];

			foreach($cols as $key => $c)
				$new[$key] = $c['label'] ?? ucfirst($key);

			return $new;

		}, 999);
	}

	/* Column Output */
	if($pt === 'attachment') {

		add_action('manage_media_custom_column', function($col, $id) use ($cols){

			if(!isset($cols[$col])) return;

			$type = $cols[$col]['type'];

			echo bp_match($type, [

				'bp-post-id' => $id,

				'bp-featured-image' => (function() use ($id) {
					// Framework media-replace screen (functions-media-replace.php). Falls
					// back to the edit screen if that module isn't loaded for some reason.
					$url = function_exists('bp_mr_url')
						? bp_mr_url($id)
						: admin_url('post.php?post=' . $id . '&action=edit');
					return '<a href="' . esc_url($url) . '" title="Replace media">' . wp_get_attachment_image($id, [130,130]) . '</a>';
				}),

				'bp-title' => (function() use ($id) {
					return '<a href="'.get_edit_post_link($id).'" target="_blank"><b style="color: var(--main-blue); font-size:115%">'.get_the_title($id).'</b></a><br>/'.basename(get_attached_file($id));
				}),

				'bp-modified' => get_the_modified_date('', $id),

				'value' => fn() => bp_render_meta($id, $cols, $col, 'attachment'),
				'date'  => fn() => bp_render_meta($id, $cols, $col, 'attachment'),
				'number'=> fn() => bp_render_meta($id, $cols, $col, 'attachment'),

				'bp-media_dimensions' => (function() use ($id){
					$meta = wp_get_attachment_metadata($id);
					$dims = isset($meta['width'])
						? $meta['width'].'×'.$meta['height']
						: '';

					// File weight, shown under the pixel dimensions
					$bytes = isset($meta['filesize']) ? (int) $meta['filesize'] : 0;
					if ( ! $bytes ) {
						$file = get_attached_file($id);
						if ( $file && file_exists($file) ) $bytes = filesize($file);
					}
					$weight = $bytes ? size_format($bytes, $bytes >= MB_IN_BYTES ? 1 : 0) : '';

					$out = $dims;
					if ( $weight ) $out .= ($dims ? '<br>' : '') . '<span class="bp-media-weight" style="color:#888;">' . esc_html($weight) . '</span>';
					return $out;
				}),

				'bp-taxonomy' => fn() => bp_render_taxonomy_cell(
					$id, $cols[$col]['taxonomy'], $col, 'attachment', !empty($cols[$col]['inline_edit'])
				),

			], '');

		}, 10, 2);

	} else {

		add_action("manage_{$pt}_posts_custom_column", function($col, $id) use ($cols, $pt){

			if(!isset($cols[$col])) return;

			$type = $cols[$col]['type'];

			echo bp_match($type, [

				'bp-post-id' => $id,

				'bp-title' => (function() use ($id) {
					$status = get_post_status($id);
					$status_label = '';
					$title_color = 'var(--main-blue)';

					// Add status badge for non-published posts
					if ($status === 'draft') {
						$background_color = '#fcf3cf';
						$title_color = '#856404';
					    	$status_label = '<div style="background:'.$background_color.'; color:'.$title_color.'; padding:2px 8px; border-radius:3px; font-size:15px; font-weight:600; margin: 0 0 5px -8px;">DRAFT</div>';
					} elseif ($status === 'pending') {
						$background_color = '#f0f0f1';
						$title_color = '#646970';
					    	$status_label = '<div style="background:'.$background_color.'; color:'.$title_color.'; padding:2px 8px; border-radius:3px; font-size:15px; font-weight:600; margin: 0 0 5px -8px;">PENDING</div>';
					} elseif ($status === 'future') {
						$background_color = '#cce5ff';
						$title_color = '#004085';
					    	$status_label = '<div style="background:'.$background_color.'; color:'.$title_color.'; padding:2px 8px; border-radius:3px; font-size:15px; font-weight:600; margin: 0 0 5px -8px;">SCHEDULED</div>';
					}

					return $status_label.'<a href="'.get_edit_post_link($id).'" target="_blank"><b style="color: '.$title_color.'; font-size:115%">'.get_the_title($id).'</b></a><br>/'.get_post_field('post_name', $id);
				 }),

				'meta_exists' => fn() =>
					get_post_meta($id, $cols[$col]['meta_key'], true)
						? '<span class="dashicons dashicons-yes-alt" style="color:#2ecc71;"></span>'
						: '<span class="dashicons dashicons-dismiss" style="color:#e74c3c;"></span>',

				'bp-modified' => get_the_modified_date('', $id),

				'bp-attachments' => fn() =>
					implode('', array_map(fn($a)=>
						'<a href="'.esc_url(get_edit_post_link($a->ID)).'" target="_blank">'.
							wp_get_attachment_image($a->ID, [80,80]).
						'</a>',
						get_children([
							'post_parent'=>$id,
							'post_type'=>'attachment'
						])
					)),

				'bp-featured-image' => fn() => get_the_post_thumbnail($id, [130,130]),

				'value'  => fn() => bp_render_meta($id,$cols,$col,$pt),

				// A computed column: the config supplies a callable, which is handed the post id
				// and returns ready HTML. For data that is not postmeta and not a taxonomy —
				// e.g. a store product's price range, which lives in the variants table.
				'callback' => fn() => is_callable($cols[$col]['callback'] ?? null)
					? call_user_func($cols[$col]['callback'], $id, $col, $pt)
					: '',
				'date'   => fn() => bp_render_meta($id,$cols,$col,$pt),
				'number' => fn() => bp_render_meta($id,$cols,$col,$pt),

				'bp-categories' => (function() use ($id, $pt){
					$terms = get_the_terms($id, 'category');
					if (!$terms || is_wp_error($terms)) return '';

					$links = [];
					foreach ($terms as $term) {
						$filter_url = add_query_arg([
							'bp-categories' => $term->term_id,
						], admin_url('edit.php?post_type='.$pt));
						$links[] = '<a href="'.esc_url($filter_url).'">'.wp_kses_post($term->name).'</a>';
					}
					return implode(', ', $links);
				}),

				'bp-tags' => (function() use ($id, $pt){
					$terms = get_the_terms($id, 'post_tag');
					if (!$terms || is_wp_error($terms)) return '';

					$links = [];
					foreach ($terms as $term) {
						$filter_url = add_query_arg([
							'bp-tags' => $term->term_id,
						], admin_url('edit.php?post_type='.$pt));
						$links[] = '<a href="'.esc_url($filter_url).'">'.wp_kses_post($term->name).'</a>';
					}
					return implode(', ', $links);
				}),

				'bp-author' => fn() =>
					get_the_author_meta('display_name', get_post_field('post_author', $id)),

				'bp-menu_order' => fn() => bp_render_menu_order($id, $cols, $col),

				'bp-meta_number' => ($v = (int) get_post_meta($id, $cols[$col]['meta_key'], true))
					? str_repeat('⭐', $v)
					: '',

				'bp-taxonomy' => fn() => bp_render_taxonomy_cell(
					$id, $cols[$col]['taxonomy'], $col, $pt, !empty($cols[$col]['inline_edit'])
				),
			], '');

		}, 10, 2);
	}

	/* Sortable */
	// Add this to your bp_admin_columns function, in the sortable section
	// This handles sorting meta values that contain post IDs by the post title instead of ID

	/* Sortable - Enhanced for Post ID Meta Values */
	if($pt === 'attachment'){

	    add_filter('manage_upload_sortable_columns', function($sortable) use ($cols){

		   foreach($cols as $k=>$c)
			  if(!empty($c['sortable']))
				 $sortable[$k] = $k;

		   return $sortable;

	    });

	} else {

	    add_filter("manage_edit-{$pt}_sortable_columns", function($sortable) use ($cols){

		   foreach($cols as $k=>$c)
			  if(!empty($c['sortable']))
				 $sortable[$k] = $k;

		   return $sortable;

	    });

	    // Handle orderby for meta values that are post IDs
	    add_filter('posts_clauses', function($clauses, $query) use ($pt, $cols) {
			global $wpdb;

			if (!is_admin() || !$query->is_main_query()) {
				return $clauses;
			}

			if ($query->get('post_type') !== $pt) {
				return $clauses;
			}

			$orderby = $query->get('orderby');

			if (!$orderby || !isset($cols[$orderby])) {
				return $clauses;
			}

			$col_type = $cols[$orderby]['type'] ?? '';

			// Only handle bp-meta_value columns
			if ($col_type === 'exists') {
				return $clauses;
			}

			$meta_key = $cols[$orderby]['meta_key'] ?? '';

			if (!$meta_key) {
				return $clauses;
			}

			$order = $query->get('order') ?: 'ASC';

			// Join the posts table for the related post
			$clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} AS mt1 ON {$wpdb->posts}.ID = mt1.post_id AND mt1.meta_key = '{$meta_key}'";
			$clauses['join'] .= " LEFT JOIN {$wpdb->posts} AS p2 ON mt1.meta_value = p2.ID";

			// Order by the related post's title (or the meta value if it's not a valid post ID)
			$clauses['orderby'] = "COALESCE(p2.post_title, mt1.meta_value) {$order}";

			// Make sure we're grouping correctly to avoid duplicates
			$clauses['groupby'] = "{$wpdb->posts}.ID";

			return $clauses;

		}, 10, 2);
	}

	add_filter('posts_clauses', function($clauses, $query) use ($pt) {
		global $wpdb;

		if (!is_admin() || !$query->is_main_query() || $query->get('post_type') !== $pt) return $clauses;

		$status_order = "
			CASE {$wpdb->posts}.post_status
				WHEN 'publish' THEN 0
				WHEN 'draft' THEN 1
				WHEN 'pending' THEN 2
				WHEN 'future' THEN 3
				ELSE 4
			END
		";


		// If user did NOT manually click a column
		if (!isset($_GET['orderby'])) {

			$clauses['orderby'] = "
				{$status_order},
				{$wpdb->posts}.post_modified DESC
			";

			return $clauses;
		}


		// Prepend to existing ORDER BY
		$clauses['orderby'] = "{$status_order}, " . $clauses['orderby'];

		return $clauses;

	}, 20, 2);

	/* Filterable Dropdowns */
	add_action('restrict_manage_posts', function() use ($pt, $cols){

		$screen = get_current_screen();
		if (!$screen || $screen->post_type !== $pt) return;

		if (!is_admin()) return;

		foreach ($cols as $key => $c) {

			if (empty($c['filterable'])) continue;

			$type  = $c['type'] ?? '';
			$value = $_GET[$key] ?? '';

			// META EXISTS
			if ($type === 'meta_exists') {
				echo '<select name="'.esc_attr($key).'">';
				echo '<option value="">All '.wp_kses_post($c['label']).'</option>';
				echo '<option value="yes" '.selected($value,'yes',false).'>Has '.wp_kses_post($c['label']).'</option>';
				echo '<option value="no"  '.selected($value,'no',false).'>No '.wp_kses_post($c['label']).'</option>';
				echo '</select>';
			}

			// TAXONOMY
			if ($type === 'bp-taxonomy') {

				$terms = get_terms([
					'taxonomy'   => $c['taxonomy'],
					'hide_empty' => false,
				]);

				echo '<select name="'.esc_attr($key).'">';
				echo '<option value="">All '.wp_kses_post($c['label']).'</option>';
				echo '<option value="__has__" '.selected($value,'__has__',false).'>Has '.wp_kses_post($c['label']).'</option>';
				echo '<option value="__none__" '.selected($value,'__none__',false).'>No '.wp_kses_post($c['label']).'</option>';
				echo '<option disabled>──────────</option>';

				foreach ($terms as $term) {
					echo '<option value="'.esc_attr($term->term_id).'" '.selected($value,$term->term_id,false).'>'.wp_kses_post($term->name).'</option>';
				}

				echo '</select>';
			}
		}
	});

	/* Query Filters */
	add_action('pre_get_posts', function($q) use ($pt, $cols){

		if (!is_admin()) return;

		global $pagenow;
		$expected_page = ($pt === 'attachment') ? 'upload.php' : 'edit.php';
		if ($pagenow !== $expected_page) return;

		$post_type = $q->get('post_type');

		if (
			(is_array($post_type) && !in_array($pt, $post_type, true)) ||
			(!is_array($post_type) && $post_type !== $pt)
		) return;

		$meta_query = (array) ($q->get('meta_query') ?: []);
		$tax_query = [];

		$existing_tax = $q->get('tax_query');
		if (!empty($existing_tax) && is_array($existing_tax))
			$tax_query = $existing_tax;

		foreach ($cols as $key => $c) {

			if (empty($c['filterable'])) continue;

			$type  = $c['type'] ?? '';
			$value = $_GET[$key] ?? '';

			if ($value === '' || $value === null) continue;

			// META EXISTS
			if ($type === 'meta_exists') {

				if ($value === 'yes') {
					$meta_query[] = [
						'key'     => $c['meta_key'],
						'value'   => '',
						'compare' => '!=',
					];
				}

				if ($value === 'no') {
					$meta_query[] = [
						'relation' => 'OR',
						[
							'key'     => $c['meta_key'],
							'compare' => 'NOT EXISTS',
						],
						[
							'key'     => $c['meta_key'],
							'value'   => '',
							'compare' => '=',
						],
					];
				}
			}

			// TAXONOMY
			if ($type === 'bp-taxonomy') {

				unset($q->query_vars[$key]);


				// Has any term
				if ($value === '__has__') {

					$tax_query[] = [
						'taxonomy' => $c['taxonomy'],
						'operator' => 'EXISTS',
					];

					continue;
				}

				// Has no terms
				if ($value === '__none__') {

					$tax_query[] = [
						'taxonomy' => $c['taxonomy'],
						'operator' => 'NOT EXISTS',
					];

					continue;
				}

				// Specific term
				$term_id = (int) $value;
				if ($term_id <= 0) continue;

				$tax_query[] = [
					'taxonomy'         => $c['taxonomy'],
					'field'            => 'term_id',
					'terms'            => [$term_id],
					'include_children' => false,
				];
			}
		}

		if (!empty($meta_query)) {
			$q->set('meta_query', array_merge(['relation' => 'AND'], $meta_query));
		}

		if (!empty($tax_query)) {
			$q->set('tax_query', [
				'relation' => 'AND',
				...$tax_query
			]);
		}

	}, 999);

	/* Persistent Sort Preference */
	// Configs registered from inside admin_init (site configs, the store, the CPT default)
	// would add this at a priority that already ran, so it never fired — queue it last instead.
	add_action('admin_init', function() use ($pt) {

		global $pagenow;

		if ($pt === 'attachment') {
			if ($pagenow !== 'upload.php') return;
		} else {
			if ($pagenow !== 'edit.php') return;
			$current_pt = $_GET['post_type'] ?? 'post';
			if ($current_pt !== $pt) return;
		}

		$user_id = get_current_user_id();
		if (!$user_id) return;

		$meta_key = 'bp_admin_sort_' . $pt;

		if (isset($_GET['orderby'])) {
			update_user_meta($user_id, $meta_key, [
				'orderby' => sanitize_key($_GET['orderby']),
				'order'   => in_array(strtoupper($_GET['order'] ?? ''), ['ASC', 'DESC'])
					? strtoupper($_GET['order'])
					: 'ASC',
			]);
		} else {
			$saved = get_user_meta($user_id, $meta_key, true);
			if ($saved && !empty($saved['orderby'])) {
				wp_redirect(add_query_arg([
					'orderby' => $saved['orderby'],
					'order'   => strtolower($saved['order']),
				]));
				exit;
			}
		}

	}, doing_action('admin_init') ? PHP_INT_MAX : 10);
}

add_filter('posts_request', function($sql, $query){

	if (!is_admin()) return $sql;
	if (!$query->is_main_query()) return $sql;

	//error_log("MAIN QUERY:");
	//error_log($sql);

	return $sql;

}, 10, 2);

/*--------------------------------------------------------------
# Inline Editing System
--------------------------------------------------------------*/

// Enqueue inline editing JavaScript
add_action('admin_enqueue_scripts', function($hook){

	// Only load on post list pages and users page
	if (!in_array($hook, ['edit.php', 'upload.php', 'users.php'])) return;

	// Register a dummy script handle so we can attach inline script
	wp_register_script('bp-inline-edit', false, [], false, true);
	wp_enqueue_script('bp-inline-edit');

	// Add inline script
	$script = "
	document.addEventListener('DOMContentLoaded', function(){

		// ===== HELPER FUNCTIONS =====

		function ajaxPost(action, data) {
			var params = new URLSearchParams();
			params.append('action', action);
			for (var key in data) {
				if (Array.isArray(data[key])) {
					data[key].forEach(function(val) {
						params.append(key + '[]', val);
					});
				} else {
					params.append(key, data[key]);
				}
			}
			return fetch(ajaxurl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: params.toString()
			}).then(function(r){ return r.json(); });
		}

		function createEl(tag, attrs, html) {
			var el = document.createElement(tag);
			if (attrs) {
				for (var key in attrs) {
					if (key === 'style' && typeof attrs[key] === 'object') {
						Object.assign(el.style, attrs[key]);
					} else if (key.indexOf('data-') === 0) {
						el.setAttribute(key, attrs[key]);
					} else if (key === 'className') {
						el.className = attrs[key];
					} else {
						el[key] = attrs[key];
					}
				}
			}
			if (html !== undefined) el.innerHTML = html;
			return el;
		}

		function makeEditableSpan(className, dataset, text) {
			var span = createEl('span', {
				className: className,
				title: 'Click to edit'
			});
			span.style.cursor = 'pointer';
			span.style.borderBottom = 'var(--inline-edit)';
			for (var key in dataset) {
				span.setAttribute('data-' + key, dataset[key]);
			}
			span.textContent = text;
			return span;
		}

		// Collect IDs of all checked rows. If the edited row is itself checked
		// (and 2+ rows are selected), return the whole set for bulk editing;
		// otherwise just the edited row.
		function bpBulkTargets(editedId) {
			var ids = [];
			document.querySelectorAll('.check-column input[type=\"checkbox\"]:checked').forEach(function(box){
				if (/^[0-9]+$/.test(box.value)) ids.push(box.value);
			});
			if (ids.length > 1 && ids.indexOf(String(editedId)) !== -1) return ids;
			return [String(editedId)];
		}

		// Apply server-rendered cell HTML to affected rows (optionally skipping the
		// edited row, whose cell may be mid-edit).
		function bpApplyResults(results, skipId, column) {
			for (var pid in results) {
				if (skipId !== null && pid === String(skipId)) continue;
				var box = document.querySelector('.check-column input[value=\"' + pid + '\"]');
				if (!box) continue;
				var row = box.closest('tr');
				if (!row) continue;
				var cell = row.querySelector('.column-' + column);
				if (cell) cell.innerHTML = results[pid];
			}
		}


		// ===== POST META INLINE EDITING (ENHANCED WITH POST SEARCH) =====

		document.addEventListener('click', function(e){

			var span = e.target.closest('.bp-inline-edit');
			if (!span) return;

			var postId = span.getAttribute('data-post-id');
			var metaKey = span.getAttribute('data-meta-key');
			var rawValue = span.getAttribute('data-raw-value'); // Store the actual ID/value
			var currentValue = span.textContent.trim();

			// Prevent double-click creating multiple inputs
			if (span.classList.contains('editing')) return;
			span.classList.add('editing');

			// Replace with input field
			var fieldType = span.getAttribute('data-field-type') || 'value';

			var input = createEl('input', {
				type: fieldType === 'date' ? 'date' : 'text',
				className: 'bp-inline-input'
			});
			input.style.width = '100%';
			input.style.padding = '3px';
			var rawValue = span.getAttribute('data-raw-value') || '';

			if (fieldType === 'date') {
				input.value = rawValue || '';
			} else {
				input.value = (currentValue === '—') ? '' : currentValue;
			}

			input.setAttribute('data-raw-value', rawValue);
			span.replaceWith(input);
			input.focus();
			input.select();

			// Save handler
			function saveField(e) {
				if (e.type === 'keypress' && e.which !== 13) return;
				if (e.type === 'keypress') e.preventDefault();

				// Prevent double-fire
				input.removeEventListener('blur', saveField);
				input.removeEventListener('keypress', saveField);

				var newValue = input.value;

				var loading = makeEditableSpan('bp-inline-edit', { 'post-id': postId, 'meta-key': metaKey }, 'Saving...');
				input.replaceWith(loading);

				// Check if we need to resolve a post name to ID
				ajaxPost('bp_resolve_meta_value', {
					meta_key: metaKey,
					value: newValue,
					nonce: '".wp_create_nonce("bp_inline_edit")."'
				}).then(function(resolveResponse){
					if (resolveResponse.success) {

						var valueToSave = resolveResponse.data.resolved_value;
						var displayValue = resolveResponse.data.display_value;

						// Now save the resolved value
						return ajaxPost('bp_inline_edit_save', {
							post_id: postId,
							meta_key: metaKey,
							meta_value: valueToSave,
							nonce: '".wp_create_nonce("bp_inline_edit")."'
						}).then(function(response){
							if (response.success) {
								var newSpan = makeEditableSpan('bp-inline-edit', {
									'post-id': postId,
									'meta-key': metaKey,
									'raw-value': valueToSave
								}, displayValue || '—');
								loading.replaceWith(newSpan);
							} else {
								alert('Error: ' + (response.data || 'Failed to save'));
								loading.replaceWith(span);
							}
						});
					} else {
						alert('Error: ' + (resolveResponse.data || 'Failed to resolve value'));
						loading.replaceWith(span);
					}
				}).catch(function(){
					alert('Error saving field');
					loading.replaceWith(span);
				});
			}

			input.addEventListener('blur', saveField);
			input.addEventListener('keypress', saveField);

			// Cancel on Escape
			input.addEventListener('keydown', function(e){
				if (e.which === 27) {
					var cancelSpan = makeEditableSpan('bp-inline-edit', {
						'post-id': postId,
						'meta-key': metaKey,
						'raw-value': rawValue
					}, currentValue);
					input.replaceWith(cancelSpan);
				}
			});
		});


		// ===== MENU ORDER INLINE EDITING (numeric, bulk-aware) =====

		document.addEventListener('click', function(e){

			var span = e.target.closest('.bp-inline-edit-order');
			if (!span) return;
			if (span.classList.contains('editing')) return;
			span.classList.add('editing');

			var postId = span.getAttribute('data-post-id');
			var rawValue = span.getAttribute('data-raw-value') || '0';

			var input = createEl('input', { type: 'number', className: 'bp-inline-input' });
			input.style.width = '60px';
			input.style.padding = '3px';
			input.value = rawValue;
			span.replaceWith(input);
			input.focus();
			input.select();

			function orderSpan(val){
				return makeEditableSpan('bp-inline-edit-order', { 'post-id': postId, 'raw-value': val }, String(val));
			}

			function saveOrder(ev){
				if (ev.type === 'keypress' && ev.which !== 13) return;
				if (ev.type === 'keypress') ev.preventDefault();
				input.removeEventListener('blur', saveOrder);
				input.removeEventListener('keypress', saveOrder);

				var newValue = input.value;
				var targets = bpBulkTargets(postId);

				var loading = orderSpan('...');
				input.replaceWith(loading);

				ajaxPost('bp_inline_edit_order_save', {
					post_ids: targets,
					menu_order: newValue,
					nonce: '".wp_create_nonce("bp_inline_edit")."'
				}).then(function(response){
					if (response.success) {
						loading.replaceWith(orderSpan(response.data.menu_order));
						if (response.data.results) bpApplyResults(response.data.results, postId, 'bp-menu_order');
					} else {
						alert('Error: ' + (response.data || 'Failed to save'));
						loading.replaceWith(orderSpan(rawValue));
					}
				}).catch(function(){
					alert('Error saving order');
					loading.replaceWith(orderSpan(rawValue));
				});
			}

			input.addEventListener('blur', saveOrder);
			input.addEventListener('keypress', saveOrder);
			input.addEventListener('keydown', function(ev){
				if (ev.which === 27) input.replaceWith(orderSpan(rawValue));
			});
		});


		// ===== TAXONOMY INLINE EDITING (instant toggle, no save button) =====

		document.addEventListener('click', function(e){

			var btn = e.target.closest('.bp-taxonomy-edit');
			if (!btn) return;

			var postId = btn.getAttribute('data-post-id');
			var taxonomy = btn.getAttribute('data-taxonomy');
			var column = btn.getAttribute('data-column');
			var pt = btn.getAttribute('data-pt');
			var cell = btn.closest('td');

			if (btn.classList.contains('editing')) return;
			btn.classList.add('editing');

			// Remember the display so we can restore it when the editor closes
			var savedDisplay = cell.innerHTML;

			cell.innerHTML = '<span>Loading...</span>';

			ajaxPost('bp_get_taxonomy_terms', {
				post_id: postId,
				taxonomy: taxonomy,
				nonce: '".wp_create_nonce("bp_taxonomy_edit")."'
			}).then(function(response){
				if (response.success) {

					var allTerms = response.data.all_terms;
					var currentTerms = response.data.current_terms;

					var html = '<div class=\"bp-taxonomy-editor\" data-post-id=\"'+postId+'\" data-taxonomy=\"'+taxonomy+'\" data-column=\"'+column+'\" data-pt=\"'+pt+'\" style=\"background:#fff; border:1px solid #ddd; padding:10px; max-height:220px; overflow-y:auto;\">';

					allTerms.forEach(function(term){
						var checked = currentTerms.indexOf(term.term_id) !== -1 ? 'checked' : '';
						html += '<label style=\"display:block; margin:3px 0; cursor:pointer;\"><input type=\"checkbox\" value=\"'+term.term_id+'\" '+checked+'> '+term.name+'</label>';
					});

					html += '<div class=\"bp-tax-addrow\" style=\"margin-top:8px; padding-top:8px; border-top:1px solid #eee; display:flex; gap:4px;\"><input type=\"text\" class=\"bp-tax-new\" placeholder=\"Add new&hellip;\" style=\"flex:1; min-width:0;\"><button type=\"button\" class=\"button button-small bp-tax-add\">Add</button></div>';

					html += '</div>';

					cell.innerHTML = html;

					var editor = cell.querySelector('.bp-taxonomy-editor');
					editor._bpDisplay = savedDisplay;

					// Close when the user clicks outside the editor
					setTimeout(function(){
						function onDocClick(ev){
							if (ev.target.closest('.bp-taxonomy-editor') === editor) return;
							document.removeEventListener('click', onDocClick);
							cell.innerHTML = editor._bpDisplay;
						}
						document.addEventListener('click', onDocClick);
					}, 0);

				} else {
					alert('Error loading terms');
					cell.innerHTML = savedDisplay;
				}
			}).catch(function(){
				alert('Error loading terms');
				cell.innerHTML = savedDisplay;
			});
		});

		// Toggle a term the instant its checkbox changes
		document.addEventListener('change', function(e){

			var cb = e.target;
			if (!cb.matches || !cb.matches('.bp-taxonomy-editor input[type=\"checkbox\"]')) return;

			var editor = cb.closest('.bp-taxonomy-editor');
			var postId = editor.getAttribute('data-post-id');
			var taxonomy = editor.getAttribute('data-taxonomy');
			var column = editor.getAttribute('data-column');
			var pt = editor.getAttribute('data-pt');

			cb.disabled = true;

			ajaxPost('bp_toggle_taxonomy_term', {
				post_ids: bpBulkTargets(postId),
				taxonomy: taxonomy,
				term_id: cb.value,
				state: cb.checked ? 'add' : 'remove',
				column: column,
				pt: pt,
				nonce: '".wp_create_nonce("bp_taxonomy_edit")."'
			}).then(function(response){
				if (response.success) {
					var results = response.data.results || {};
					if (results[postId] !== undefined) editor._bpDisplay = results[postId];
					bpApplyResults(results, postId, column);
				} else {
					cb.checked = !cb.checked;
					alert('Error: ' + (response.data || 'Failed to update'));
				}
				cb.disabled = false;
			}).catch(function(){
				cb.checked = !cb.checked;
				alert('Error updating term');
				cb.disabled = false;
			});
		});

		// Create a brand-new term from the editor's text box, then check it on.
		function bpAddNewTerm(editor) {
			var input = editor.querySelector('.bp-tax-new');
			if (!input) return;
			var name = (input.value || '').trim();
			if (!name) return;
			var postId = editor.getAttribute('data-post-id');
			var taxonomy = editor.getAttribute('data-taxonomy');
			var column = editor.getAttribute('data-column');
			var pt = editor.getAttribute('data-pt');
			input.disabled = true;
			ajaxPost('bp_add_taxonomy_term', {
				post_id: postId, taxonomy: taxonomy, name: name, column: column, pt: pt,
				nonce: '".wp_create_nonce("bp_taxonomy_edit")."'
			}).then(function(response){
				input.disabled = false;
				if (!response.success) { alert('Could not add term: ' + (response.data || 'error')); return; }
				var d = response.data;
				var ex = editor.querySelector('input[type=checkbox][value=\"' + d.term_id + '\"]');
				if (ex) { ex.checked = true; }
				else {
					var label = document.createElement('label');
					label.style.cssText = 'display:block; margin:3px 0; cursor:pointer;';
					var cb = document.createElement('input');
					cb.type = 'checkbox'; cb.checked = true; cb.value = d.term_id;
					label.appendChild(cb);
					label.appendChild(document.createTextNode(' ' + d.name));
					var addRow = editor.querySelector('.bp-tax-addrow');
					editor.insertBefore(label, addRow);
				}
				if (d.cell) editor._bpDisplay = d.cell;
				input.value = ''; input.focus();
			}).catch(function(){ input.disabled = false; alert('Could not add term.'); });
		}

		document.addEventListener('click', function(e){
			var btn = e.target.closest('.bp-tax-add');
			if (!btn) return;
			e.preventDefault();
			var editor = btn.closest('.bp-taxonomy-editor');
			if (editor) bpAddNewTerm(editor);
		});

		document.addEventListener('keydown', function(e){
			if (e.key !== 'Enter') return;
			var t = e.target;
			if (!t.classList || !t.classList.contains('bp-tax-new')) return;
			e.preventDefault();
			var editor = t.closest('.bp-taxonomy-editor');
			if (editor) bpAddNewTerm(editor);
		});

		// Remove a term via its remove button on the display
		document.addEventListener('click', function(e){

			var btn = e.target.closest('.bp-term-remove');
			if (!btn) return;

			e.preventDefault();

			var cell = btn.closest('td');
			var postId = btn.getAttribute('data-post-id');
			var taxonomy = btn.getAttribute('data-taxonomy');
			var termId = btn.getAttribute('data-term-id');
			var column = btn.getAttribute('data-column');
			var pt = btn.getAttribute('data-pt');

			btn.disabled = true;

			ajaxPost('bp_toggle_taxonomy_term', {
				post_ids: bpBulkTargets(postId),
				taxonomy: taxonomy,
				term_id: termId,
				state: 'remove',
				column: column,
				pt: pt,
				nonce: '".wp_create_nonce("bp_taxonomy_edit")."'
			}).then(function(response){
				if (response.success) {
					var results = response.data.results || {};
					if (results[postId] !== undefined) cell.innerHTML = results[postId];
					bpApplyResults(results, postId, column);
				} else {
					alert('Error: ' + (response.data || 'Failed to remove'));
					btn.disabled = false;
				}
			}).catch(function(){
				alert('Error removing term');
				btn.disabled = false;
			});
		});


		// ===== USER META INLINE EDITING =====

		document.addEventListener('click', function(e){

			var span = e.target.closest('.bp-inline-edit-user');
			if (!span) return;

			var userId = span.getAttribute('data-user-id');
			var field = span.getAttribute('data-field');
			var currentValue = span.textContent.trim();

			if (span.classList.contains('editing')) return;
			span.classList.add('editing');

			var fieldType = span.getAttribute('data-field-type') || 'value';

			var input = createEl('input', {
				type: fieldType === 'date' ? 'date' : 'text',
				className: 'bp-inline-input'
			});
			input.style.width = '100%';
			input.style.padding = '3px';
			var rawValue = span.getAttribute('data-raw-value') || '';

			if (fieldType === 'date') {
				input.value = rawValue || '';
			} else {
				input.value = (currentValue === '—') ? '' : currentValue;
			}

			span.replaceWith(input);
			input.focus();
			input.select();

			function saveUserField(e) {
				if (e.type === 'keypress' && e.which !== 13) return;
				if (e.type === 'keypress') e.preventDefault();

				input.removeEventListener('blur', saveUserField);
				input.removeEventListener('keypress', saveUserField);

				var newValue = input.value;

				var loading = makeEditableSpan('bp-inline-edit-user', { 'user-id': userId, 'field': field }, 'Saving...');
				input.replaceWith(loading);

				ajaxPost('bp_inline_edit_user_save', {
					user_id: userId,
					field: field,
					value: newValue,
					nonce: '".wp_create_nonce("bp_inline_edit_user")."'
				}).then(function(response){
					if (response.success) {
						var newSpan = makeEditableSpan('bp-inline-edit-user', { 'user-id': userId, 'field': field }, newValue || '—');
						loading.replaceWith(newSpan);
					} else {
						alert('Error: ' + (response.data || 'Failed to save'));
						loading.replaceWith(span);
					}
				}).catch(function(){
					alert('Error saving field');
					loading.replaceWith(span);
				});
			}

			input.addEventListener('blur', saveUserField);
			input.addEventListener('keypress', saveUserField);

			input.addEventListener('keydown', function(e){
				if (e.which === 27) {
					var cancelSpan = makeEditableSpan('bp-inline-edit-user', { 'user-id': userId, 'field': field }, currentValue);
					input.replaceWith(cancelSpan);
				}
			});
		});


		// ===== ROLE INLINE EDITING =====

		document.addEventListener('click', function(e){

			var btn = e.target.closest('.bp-inline-edit-role');
			if (!btn) return;

			var userId = btn.getAttribute('data-user-id');
			var currentRoles = btn.getAttribute('data-current-roles') ? btn.getAttribute('data-current-roles').toString().split(',') : [];
			var cell = btn.closest('td');

			if (btn.classList.contains('editing')) return;
			btn.classList.add('editing');

			cell.innerHTML = '<span>Loading...</span>';

			ajaxPost('bp_get_user_roles', {
				nonce: '".wp_create_nonce("bp_user_role_edit")."'
			}).then(function(response){
				if (response.success) {

					var roles = response.data.roles;

					var html = '<div class=\"bp-role-editor\" data-user-id=\"'+userId+'\" style=\"background:#fff; border:1px solid #ddd; padding:10px; max-height:200px; overflow-y:auto;\">';

					for (var roleKey in roles) {
						var checked = currentRoles.indexOf(roleKey) !== -1 ? 'checked' : '';
						html += '<label style=\"display:block; margin:3px 0;\"><input type=\"checkbox\" value=\"'+roleKey+'\" '+checked+'> '+roles[roleKey]+'</label>';
					}

					html += '<div style=\"margin-top:10px;\"><button type=\"button\" class=\"button button-primary bp-role-save\">Save</button> <button type=\"button\" class=\"button bp-role-cancel\">Cancel</button></div>';
					html += '</div>';

					cell.innerHTML = html;

				} else {
					alert('Error loading roles');
					location.reload();
				}
			}).catch(function(){
				alert('Error loading roles');
				location.reload();
			});
		});

		// Role save
		document.addEventListener('click', function(e){

			var btn = e.target.closest('.bp-role-save');
			if (!btn) return;

			var editor = btn.closest('.bp-role-editor');
			var cell = btn.closest('td');
			var userId = editor.getAttribute('data-user-id');

			var roleKeys = [];
			editor.querySelectorAll('input[type=\"checkbox\"]:checked').forEach(function(cb){
				roleKeys.push(cb.value);
			});

			cell.innerHTML = '<span>Saving...</span>';

			ajaxPost('bp_save_user_roles', {
				user_id: userId,
				roles: roleKeys,
				nonce: '".wp_create_nonce("bp_user_role_edit")."'
			}).then(function(response){
				if (response.success) {
					location.reload();
				} else {
					alert('Error: ' + (response.data || 'Failed to save'));
					location.reload();
				}
			}).catch(function(){
				alert('Error saving roles');
				location.reload();
			});
		});

		// Role cancel
		document.addEventListener('click', function(e){
			if (e.target.closest('.bp-role-cancel')) location.reload();
		});
	});
	";

	wp_add_inline_script('bp-inline-edit', $script);
});

// AJAX handler to save inline edits
add_action('wp_ajax_bp_inline_edit_save', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_inline_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	// Get data
	$post_id = (int) $_POST['post_id'];
	$meta_key = sanitize_text_field($_POST['meta_key']);
	$meta_value = sanitize_text_field($_POST['meta_value']);

	// Verify user can edit this post
	if (!current_user_can('edit_post', $post_id)) {
		wp_send_json_error('Permission denied');
	}

	// Update or add the meta (WP handles both)
	update_post_meta($post_id, $meta_key, $meta_value);

	// Always return success unless permission failed earlier
	wp_send_json_success([
		'post_id'   => $post_id,
		'meta_key'  => $meta_key,
		'meta_value'=> $meta_value
	]);
});

// AJAX: update menu_order (bulk-aware — applies to all checked rows) for the inline editor.
add_action('wp_ajax_bp_inline_edit_order_save', function(){

	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_inline_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	$menu_order = (int) ($_POST['menu_order'] ?? 0);

	// Accept a single post_id or a post_ids[] array (bulk editing).
	if (isset($_POST['post_ids']) && is_array($_POST['post_ids'])) {
		$post_ids = array_map('intval', $_POST['post_ids']);
	} else {
		$post_ids = [(int) ($_POST['post_id'] ?? 0)];
	}
	$post_ids = array_values(array_unique(array_filter($post_ids)));

	if (empty($post_ids)) {
		wp_send_json_error('No posts specified');
	}

	global $wpdb;
	$results = [];

	foreach ($post_ids as $pid) {

		// Skip any post the current user can't edit.
		if (!current_user_can('edit_post', $pid)) continue;

		// Update menu_order only (no post_modified bump), then refresh caches.
		$wpdb->update($wpdb->posts, ['menu_order' => $menu_order], ['ID' => $pid]);
		clean_post_cache($pid);

		$results[$pid] = bp_menu_order_span($pid, $menu_order);
	}

	if (empty($results)) {
		wp_send_json_error('Failed to update order');
	}

	wp_send_json_success([
		'menu_order' => $menu_order,
		'results'    => $results,
	]);
});

// AJAX handler to resolve meta values (convert post names to IDs, format dates/currency, etc.)
add_action('wp_ajax_bp_resolve_meta_value', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_inline_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	$meta_key = sanitize_text_field($_POST['meta_key']);
	$value = sanitize_text_field($_POST['value']);

	// Empty value - return as-is
	if (empty($value)) {
		wp_send_json_success([
			'resolved_value' => '',
			'display_value' => '—'
		]);
	}

	// Try to find a post by this name (for sire, dam, etc.)
	// (get_page_by_title() is deprecated since WP 6.2 — this is its documented replacement)
	$found = get_posts([
		'post_type'      => get_post_types(['public' => true], 'names'),
		'title'          => $value,
		'post_status'    => 'any',
		'posts_per_page' => 1,
		'orderby'        => 'ID',
		'order'          => 'ASC',
	]);
	$post = $found[0] ?? null;

	if ($post) {
		// Found a post - return its ID and title
		wp_send_json_success([
			'resolved_value' => $post->ID,
			'display_value' => $post->post_title
		]);
	}

	// Normalize date formats to YYYY-MM-DD
	$date = null;

	// Format: YYYY-MM-DD
	if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
		$date = DateTime::createFromFormat('Y-m-d', $value);
	}

	// Format: YYYYMMDD
	elseif (preg_match('/^\d{8}$/', $value)) {
		$date = DateTime::createFromFormat('Ymd', $value);
	}

	if ($date) {
		$normalized = $date->format('Y-m-d');

		wp_send_json_success([
			'resolved_value' => $normalized,          // Always save dashed
			'display_value'  => $date->format('F j, Y')
		]);
	}


	// Check if it's currency (starts with $ or is numeric for price/deposit fields)
	if (bp_is_money_key($meta_key)) {
		// Remove $ and commas, keep just numbers
		$numeric = preg_replace('/[^0-9.]/', '', $value);
		if (is_numeric($numeric)) {
			wp_send_json_success([
				'resolved_value' => $numeric,
				'display_value' => '$' . number_format($numeric, 0)
			]);
		}
	}

	// Default - return as-is
	wp_send_json_success([
		'resolved_value' => $value,
		'display_value' => $value
	]);
});

// AJAX handler to get taxonomy terms for editing
add_action('wp_ajax_bp_get_taxonomy_terms', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_taxonomy_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	$post_id = (int) $_POST['post_id'];
	$taxonomy = sanitize_text_field($_POST['taxonomy']);

	// Verify user can edit this post
	if (!current_user_can('edit_post', $post_id)) {
		wp_send_json_error('Permission denied');
	}

	// Get all terms for this taxonomy
	$all_terms = get_terms([
		'taxonomy' => $taxonomy,
		'hide_empty' => false,
	]);

	if (is_wp_error($all_terms)) {
		wp_send_json_error('Failed to load terms');
	}

	// Get current terms assigned to this post
	$current_terms = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);

	if (is_wp_error($current_terms)) {
		$current_terms = [];
	}

	// Format for JSON
	$terms_data = array_map(function($term) {
		return [
			'term_id' => $term->term_id,
			'name' => $term->name,
		];
	}, $all_terms);

	wp_send_json_success([
		'all_terms' => $terms_data,
		'current_terms' => array_map('intval', $current_terms),
	]);
});

// AJAX handler to add/remove a taxonomy term on one or more posts, returns refreshed cells
add_action('wp_ajax_bp_toggle_taxonomy_term', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_taxonomy_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	$taxonomy = sanitize_text_field($_POST['taxonomy']);
	$term_id  = (int) $_POST['term_id'];
	$state    = sanitize_text_field($_POST['state'] ?? '');
	$column   = sanitize_text_field($_POST['column'] ?? '');
	$pt       = sanitize_text_field($_POST['pt'] ?? '');

	// Accept a single post_id or a post_ids[] array (bulk editing)
	if (isset($_POST['post_ids']) && is_array($_POST['post_ids'])) {
		$post_ids = array_map('intval', $_POST['post_ids']);
	} else {
		$post_ids = [(int) ($_POST['post_id'] ?? 0)];
	}
	$post_ids = array_values(array_unique(array_filter($post_ids)));

	if (empty($post_ids)) {
		wp_send_json_error('No posts specified');
	}

	if (!taxonomy_exists($taxonomy)) {
		wp_send_json_error('Invalid taxonomy');
	}

	$results = [];

	foreach ($post_ids as $pid) {

		// Skip any post the current user can't edit
		if (!current_user_can('edit_post', $pid)) continue;

		if ($state === 'add') {
			$result = wp_set_object_terms($pid, [$term_id], $taxonomy, true);
		} else {
			$result = wp_remove_object_terms($pid, [$term_id], $taxonomy);
		}

		if (is_wp_error($result)) continue;

		$results[$pid] = bp_render_taxonomy_cell($pid, $taxonomy, $column, $pt, true);
	}

	if (empty($results)) {
		wp_send_json_error('Failed to update terms');
	}

	wp_send_json_success([
		'results' => $results,
	]);
});

// AJAX: create a new taxonomy term (if it doesn't exist) and assign it to the post.
add_action('wp_ajax_bp_add_taxonomy_term', function(){

	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_taxonomy_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	$post_id  = (int) ($_POST['post_id'] ?? 0);
	$taxonomy = sanitize_text_field($_POST['taxonomy'] ?? '');
	$name     = trim(wp_unslash($_POST['name'] ?? ''));
	$column   = sanitize_text_field($_POST['column'] ?? '');
	$pt       = sanitize_text_field($_POST['pt'] ?? '');

	if (!taxonomy_exists($taxonomy))              wp_send_json_error('Invalid taxonomy');
	if ($name === '')                             wp_send_json_error('Empty term name');
	if (!current_user_can('edit_post', $post_id)) wp_send_json_error('Permission denied');

	$tax_obj = get_taxonomy($taxonomy);
	if (!$tax_obj || !current_user_can($tax_obj->cap->edit_terms)) {
		wp_send_json_error('You are not allowed to create terms');
	}

	// Reuse an existing term of the same name, otherwise create it.
	$existing = get_term_by('name', $name, $taxonomy);
	if ($existing && !is_wp_error($existing)) {
		$term_id = (int) $existing->term_id;
	} else {
		$res = wp_insert_term($name, $taxonomy);
		if (is_wp_error($res)) {
			$maybe = term_exists($name, $taxonomy);             // slug/race collision
			if ($maybe) {
				$term_id = (int) (is_array($maybe) ? $maybe['term_id'] : $maybe);
			} else {
				wp_send_json_error($res->get_error_message());
			}
		} else {
			$term_id = (int) $res['term_id'];
		}
	}

	if ($post_id) wp_set_object_terms($post_id, [$term_id], $taxonomy, true); // append

	$term = get_term($term_id, $taxonomy);

	wp_send_json_success([
		'term_id' => $term_id,
		'name'    => ($term && !is_wp_error($term)) ? $term->name : $name,
		'cell'    => ($post_id && $column && $pt) ? bp_render_taxonomy_cell($post_id, $taxonomy, $column, $pt, true) : '',
	]);
});

// AJAX handler to save user inline edits
add_action('wp_ajax_bp_inline_edit_user_save', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_inline_edit_user')) {
		wp_send_json_error('Invalid nonce');
	}

	// Get data
	$user_id = (int) ($_POST['user_id'] ?? 0);
	$field = sanitize_text_field($_POST['field'] ?? '');
	$value = sanitize_text_field($_POST['value'] ?? '');

	// Per-USER check (edit_user, not just edit_users) and only the columns the inline editor exposes —
	// it used to write ANY user meta key (wp_user_level…) on ANY user, admins included.
	if (!current_user_can('edit_user', $user_id)) {
		wp_send_json_error('Permission denied');
	}
	if (!in_array($field, (array) apply_filters('bp_inline_edit_user_fields', ['display_name', 'first_name', 'last_name']), true)) {
		wp_send_json_error('That field cannot be edited here');
	}

	// Update based on field type
	if ($field === 'display_name') {
		// Update display_name
		$result = wp_update_user([
			'ID' => $user_id,
			'display_name' => $value
		]);

		if (is_wp_error($result)) {
			wp_send_json_error('Failed to update display name');
		}

	} else {
		// Assume it's user meta (first_name, last_name, etc.)
		$result = update_user_meta($user_id, $field, $value);

		if ($result === false) {
			wp_send_json_error('Failed to update');
		}
	}

	wp_send_json_success([
		'user_id' => $user_id,
		'field' => $field,
		'value' => $value
	]);
});

// Only someone who can already manage the site may hand out Administrator. Core leaves this to the
// promote_users cap alone, and the framework's "Manage Users" role has promote_users — so without this a
// client's user-manager account could make itself an admin, here or on WP's own Users screens.
add_filter('editable_roles', function($roles) {
	if (!current_user_can('manage_options')) unset($roles['administrator']);
	return $roles;
});

// Roles the current user may assign: role key => name (WP's editable_roles, filtered above)
function bp_assignable_roles() {
	if (!function_exists('get_editable_roles')) require_once ABSPATH . 'wp-admin/includes/user.php';
	return array_map(fn($r) => $r['name'], get_editable_roles());
}

// AJAX handler to get available user roles
add_action('wp_ajax_bp_get_user_roles', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_user_role_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	// Verify user can edit users
	if (!current_user_can('promote_users')) {
		wp_send_json_error('Permission denied');
	}

	// Only the roles this user is allowed to hand out (same list as WP's own user screen)
	$formatted_roles = [];
	foreach (bp_assignable_roles() as $role_key => $role_name) {
		$formatted_roles[$role_key] = translate_user_role($role_name);
	}

	wp_send_json_success([
		'roles' => $formatted_roles
	]);
});

// AJAX handler to save user roles (multiple)
add_action('wp_ajax_bp_save_user_roles', function(){

	// Verify nonce
	if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'bp_user_role_edit')) {
		wp_send_json_error('Invalid nonce');
	}

	// Get data
	$user_id = (int) ($_POST['user_id'] ?? 0);
	$new_roles = isset($_POST['roles']) && is_array($_POST['roles']) ? array_map('sanitize_key', $_POST['roles']) : [];

	// This used to check only edit_users and accept ANY role — so a "Manage Users" account could make
	// itself (or anyone) an administrator. Now: promote_user for THIS user, never your own account, and
	// only roles you're allowed to assign.
	if (!current_user_can('promote_user', $user_id)) {
		wp_send_json_error('Permission denied');
	}
	if ($user_id === get_current_user_id()) {
		wp_send_json_error('You cannot change your own role');
	}

	$available_roles = array_keys(bp_assignable_roles());
	foreach ($new_roles as $role) {
		if (!in_array($role, $available_roles, true)) {
			wp_send_json_error('You are not allowed to assign the role: ' . $role);
		}
	}

	// Get user object
	$user = get_userdata($user_id);

	if (!$user) {
		wp_send_json_error('User not found');
	}

	// Remove all existing roles
	foreach ($user->roles as $role) {
		$user->remove_role($role);
	}

	// Add new roles
	foreach ($new_roles as $role) {
		$user->add_role($role);
	}

	wp_send_json_success([
		'user_id' => $user_id,
		'roles' => $new_roles
	]);
});


/*--------------------------------------------------------------
# Users Admin Columns Engine
--------------------------------------------------------------*/
function bp_user_columns($config){

	$cols = $config['columns'];

	/* Columns Layout */
	add_filter('manage_users_columns', function($existing) use ($cols){

		// Start with just the checkbox
		$new = ['cb' => $existing['cb'] ?? ''];

		// Add our custom columns
		foreach($cols as $key => $c)
			$new[$key] = $c['label'] ?? ucfirst($key);

		// Remove any default WordPress columns that might conflict
		unset($new['username'], $new['name'], $new['email'], $new['role'], $new['posts']);

		// Now add them back in our order
		foreach($cols as $key => $c)
			$new[$key] = $c['label'] ?? ucfirst($key);

		return $new;

	}, 999);

	/* Column Output */
	add_filter('manage_users_custom_column', function($output, $col, $user_id) use ($cols){

		if(!isset($cols[$col])) return $output;

		$type = $cols[$col]['type'];

		return bp_match($type, [

			'user_login' => (function() use ($user_id){
				$user = get_userdata($user_id);
				return '<a href="'.esc_url(get_edit_user_link($user_id)).'" style="font-size: 115%">'.wp_kses_post($user->user_login).'</a>';
			}),

			'user_email' => fn() => get_userdata($user_id)->user_email,

			'display_name' => (function() use ($user_id, $cols, $col){
				$value = get_userdata($user_id)->display_name;

				// Check if this field is inline editable
				if (!empty($cols[$col]['inline_edit'])) {
					return '<span class="bp-inline-edit-user"
						data-user-id="'.esc_attr($user_id).'"
						data-field="display_name"
						style="cursor:pointer; border-bottom:var(--inline-edit);"
						title="Click to edit">'.wp_kses_post($value ?: '—').'</span>';
				}

				return wp_kses_post($value);
			}),

			'user_meta' => (function() use ($user_id, $cols, $col){
				$value = get_user_meta($user_id, $cols[$col]['meta_key'], true);

				// Check if this field is inline editable
				if (!empty($cols[$col]['inline_edit'])) {
					return '<span class="bp-inline-edit-user"
						data-user-id="'.esc_attr($user_id).'"
						data-field="'.esc_attr($cols[$col]['meta_key']).'"
						style="cursor:pointer; border-bottom:var(--inline-edit);"
						title="Click to edit">'.wp_kses_post($value ?: '—').'</span>';
				}

				return wp_kses_post($value);
			}),

			'user_registered' => (function() use ($user_id) {
				$user = get_userdata($user_id);

				return date_i18n('F j, Y', strtotime($user->user_registered)).'<br>'.date_i18n('g:i a', strtotime($user->user_registered));
			}),

			'user_role' => (function() use ($user_id, $cols, $col){
				$user = get_userdata($user_id);
				$roles = $user->roles;
				$current_roles = !empty($roles) ? $roles : [];

				// Display all roles
				$display_roles = !empty($current_roles) ? array_map('ucfirst', $current_roles) : ['—'];
				$display_role = implode(', ', $display_roles);

				// Check if this field is inline editable
				if (!empty($cols[$col]['inline_edit'])) {
					// Pass all current roles as comma-separated string
					$roles_string = implode(',', $current_roles);
					return '<span class="bp-inline-edit-role"
						data-user-id="'.esc_attr($user_id).'"
						data-current-roles="'.esc_attr($roles_string).'"
						style="cursor:pointer; border-bottom:var(--inline-edit);"
						title="Click to edit">'.$display_role.'</span>';
				}

				return $display_role;
			}),

			'post_count' => fn() =>count_user_posts($user_id),

		], '');

	}, 10, 3);

	/* Sortable */
	add_filter('manage_users_sortable_columns', function($sortable) use ($cols){

		foreach($cols as $k=>$c)
			if(!empty($c['sortable']))
				$sortable[$k] = $k;

		return $sortable;

	});

	/* Make columns actually sortable */
	add_action('pre_get_users', function($query) use ($cols){

		if (!is_admin()) return;

		$orderby = $query->get('orderby');

		if (!$orderby || !isset($cols[$orderby])) return;

		$type = $cols[$orderby]['type'];

		// Handle different sortable types
		if ($type === 'user_login') {
			$query->set('orderby', 'login');
		} elseif ($type === 'user_email') {
			$query->set('orderby', 'email');
		} elseif ($type === 'display_name') {
			$query->set('orderby', 'display_name');
		} elseif ($type === 'user_registered') {
			$query->set('orderby', 'registered');
		} elseif ($type === 'user_role') {
			$query->set('orderby', 'role');
		} elseif ($type === 'post_count') {
			$query->set('orderby', 'post_count');
		} elseif ($type === 'user_meta') {
			$query->set('orderby', 'meta_value');
			$query->set('meta_key', $cols[$orderby]['meta_key']);
		}

	}, 999);
}


/*--------------------------------------------------------------
# Users Config
--------------------------------------------------------------*/
bp_user_columns([
	'columns' => [

		'bp-user_login' => [
			'type' => 'user_login',
			'label' => 'Username',
			'sortable' => true,
		],

		'bp-first_name' => [
			'type' => 'user_meta',
			'meta_key' => 'first_name',
			'label' => 'First Name',
			'sortable' => true,
			'inline_edit' => true,
		],

		'bp-last_name' => [
			'type' => 'user_meta',
			'meta_key' => 'last_name',
			'label' => 'Last Name',
			'sortable' => true,
			'inline_edit' => true,
		],

		'bp-display_name' => [
			'type' => 'display_name',
			'label' => 'Display Name',
			'sortable' => true,
			'inline_edit' => true,
		],

		'bp-user_email' => [
			'type' => 'user_email',
			'label' => 'Email',
			'sortable' => true,
		],

		'bp-user_role' => [
			'type' => 'user_role',
			'label' => 'Role',
			'sortable' => true,
			'inline_edit' => true,
		],

		'bp-user-registered' => [
			'type' => 'user_registered',
			'label' => 'Registered',
			'sortable' => true,
		],

	]
]);


/*--------------------------------------------------------------
# Pages Config
--------------------------------------------------------------*/

$bp_featured_image = [
	'bp-featured-image' => [
		'type' => 'bp-featured-image',
		'label' => '',
	],
];

$bp_id = [
	'bp-post-id' => [
		'type' => 'bp-post-id',
		'label' => 'ID',
		'sortable' => true,
	],
];

$bp_title = [
	'bp-title' => [
		'type' => 'bp-title',
		'label' => 'Title',
		'sortable' => true,
	],
];

$bp_modified = [
	'bp-modified' => [
		'type' => 'bp-modified',
		'label' => 'Updated',
		'sortable' => true,
	],
];

$bp_top_bottom = [
	'bp-page-top' => [
		'type'       => 'meta_exists',
		'meta_key'   => 'page-top_text',
		'label'      => 'Top',
		'sortable'   => true,
		'filterable' => true
	],

	'bp-page-bottom' => [
		'type'       => 'meta_exists',
		'meta_key'   => 'page-bottom_text',
		'label'      => 'Bottom',
		'sortable'   => true,
		'filterable' => true
	],
];

$bp_attachments = [
	'bp-attachments' => [
		'type' => 'bp-attachments',
		'label' => 'Attachments',
	],
];

$bp_order = [
	'bp-menu_order' => [
		'type' => 'bp-menu_order',
		'label' => 'Order',
		'sortable' => true,
	],
];

$bp_author = [
	'bp-author' => [
		'type' => 'bp-author',
		'label' => 'Author',
		'sortable' => true,
	],
];

function bp_taxonomy($key, $taxonomy, $label, $args = []) {
	return [
		$key => array_merge([
			'type'       => 'bp-taxonomy',
			'taxonomy'   => $taxonomy,
			'label'      => $label,
			'sortable'   => true,
			'filterable' => true,
			'inline_edit' => true,
		], $args)
	];
}

/**
 * A COMPUTED column: $callback receives the post id and returns the cell's HTML.
 *
 * bp_meta() covers anything stored in postmeta and bp_taxonomy() anything stored as
 * a term. This covers the third case — a value that lives in the module's own table
 * and has to be worked out, like a product's price range or available stock. Not
 * sortable or inline-editable by default, because a derived value has nothing for
 * either one to write back to.
 */
function bp_col($key, $label, $callback, $args = []) {
	return [
		$key => array_merge([
			'type'       => 'callback',
			'label'      => $label,
			'callback'   => $callback,
			'sortable'   => false,
			'filterable' => false,
			'inline_edit'=> false,
		], $args)
	];
}

function bp_meta($key, $meta_key, $label, $args = []) {
	return [
		$key => array_merge([
			'type'       => 'value', // value | meta_exists | date | number | currency etc
			'meta_key'   => $meta_key,
			'label'      => $label,
			'sortable'   => true,
			'filterable' => true,
			'inline_edit'=> true,
		], $args)
	];
}

bp_admin_columns([
	'post_type' => 'page',
	'columns'   => array_merge(
		$bp_id,
		$bp_title,
		$bp_modified,
		$bp_top_bottom,
		$bp_attachments
	)
]);

bp_admin_columns([
	'post_type' => 'post',
	'columns' => array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		bp_meta('bp-reference', 'reference', 'Ref #', []),
		$bp_modified,
		bp_taxonomy('bp-categories', 'category', 'Categories', []),
		bp_taxonomy('bp-tags', 'post_tag', 'Tags', []),
		$bp_author,
	)
]);

bp_admin_columns([
	'post_type' => 'universal',
	'columns'   => array_merge(
		$bp_id,
		$bp_title,
		$bp_modified,
	)
]);

bp_admin_columns([
	'post_type' => 'landing',
	'columns'   => array_merge(
		$bp_id,
		$bp_title,
		$bp_modified,
		$bp_top_bottom,
		$bp_attachments
	)
]);

bp_admin_columns([
	'post_type' => 'products',
	'columns' => array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		bp_taxonomy('bp-product-brand', 'product-brand', 'Product Brand', []),
		bp_taxonomy('bp-product-type', 'product-type', 'Product Type', []),
		bp_taxonomy('bp-product-class', 'product-class', 'Product Class', []),
		$bp_modified,
		$bp_order,
	)
]);

bp_admin_columns([
	'post_type' => 'news',
	'columns'   => array_merge(
		$bp_id,
		$bp_title,
		$bp_modified,
		$bp_order,
		$bp_attachments
	)
]);

bp_admin_columns([
	'post_type' => 'testimonials',
	'columns'   => array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		$bp_modified,
		bp_meta('bp-platform', 'testimonial_platform', 'Platform', []),
		bp_meta('bp-testimonial_rating', 'testimonial_rating', 'Rating', ['type'=>'bp-meta_number']),
		bp_meta('bp-testimonial_location', 'testimonial_location', 'Location', ['type' => 'meta_exists']),
		bp_meta('bp-testimonial_biz', 'testimonial_biz', 'Business', ['type' => 'meta_exists']),
		bp_meta('bp-testimonial_website', 'testimonial_website', 'Website', ['type' => 'meta_exists']),
	)
]);

bp_admin_columns([
	'post_type' => 'galleries',
	'columns' =>  array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		$bp_modified,
		bp_taxonomy('bp-gallery-type', 'gallery-type', 'Type', []),
		bp_taxonomy('bp-gallery-tags', 'gallery-tags', 'Tags', []),
		$bp_order,
	)
]);

bp_admin_columns([
	'post_type' => 'jobsite_geo',
	'columns' =>  array_merge(
		$bp_id,
		$bp_title,
		bp_meta('job_date', 'job_date', 'Job Date', ['type' => 'date']),
		bp_meta('address', 'address', 'Address', []),
		bp_meta('zip', 'zip', 'ZIP', []),
		bp_taxonomy('jobsite_geo-service-areas', 'jobsite_geo-service-areas', 'City', []),
		bp_taxonomy('jobsite_geo-service-types', 'jobsite_geo-service-types', 'Service', []),
		bp_meta('review', 'review', 'Review', ['type' => 'meta_exists']),
		bp_meta('is_priority_job', 'is_priority_job', 'Priority', ['type' => 'meta_exists']),
		$bp_modified,
		bp_taxonomy('jobsite_geo-services', 'jobsite_geo-services', 'Page', []),
		$bp_attachments
	)
]);

bp_admin_columns([
	'post_type' => 'events',
	'columns' =>  array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		$bp_modified,
		bp_meta('bp-start_date', 'start_date', 'Starts', ['type' => 'date']),
		bp_meta('bp-end_date', 'end_date', 'Ends', ['type' => 'date']),
		bp_taxonomy('bp-event-cats', 'event-cats', 'Categories', ['inline_edit' => true]),
		bp_taxonomy('bp-event-tags', 'event-tags', 'Tags', ['inline_edit' => true]),
	)
]);

bp_admin_columns([
	'post_type' => 'dogs',
	'columns' =>  array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		bp_meta('call_name', 'call_name', 'Call Name', []),
		bp_meta('sex', 'sex', 'Sex', []),
		bp_meta('color', 'color', 'Color', []),
		bp_meta('birth_date', 'birth_date', 'Birth Date', ['type' => 'date']),
		bp_taxonomy('dog-tags', 'dog-tags', 'Dog Tags', []),
		$bp_modified,
	)
]);

bp_admin_columns([
	'post_type' => 'litters',
	'columns' =>  array_merge(
		$bp_title,
		bp_meta('sire', 'sire', 'Sire', []),
		bp_meta('dam', 'dam', 'Dam', []),
		bp_meta('litter_status', 'litter_status', 'Status', []),
		bp_meta('birth_date', 'birth_date', 'Due / Birth Date', ['type' => 'date']),
		bp_meta('price', 'price', 'Price', []),
		bp_meta('deposit_hold', 'deposit_hold', 'Hold', []),
		bp_meta('deposit_born', 'deposit_born', 'Upon Birth', []),
		$bp_modified,
	)
]);

bp_admin_columns([
	'post_type' => 'pro-tips',
	'columns' => array_merge(
		$bp_featured_image,
		$bp_id,
		$bp_title,
		$bp_modified,
		bp_taxonomy('pro-tips-category', 'pro-tips-category', 'Topics', []),
		$bp_author,
	)
]);

bp_admin_columns([
	'post_type' => 'elements',
	'columns'   => array_merge(
		$bp_id,
		$bp_title,
		$bp_modified,
		$bp_order,
		$bp_attachments,
	)
]);

bp_admin_columns([
	'post_type' => 'attachment',
	'columns' =>  array_merge (

			$bp_featured_image,
			$bp_title,
			$bp_id,
			bp_meta('bp-alt-text', '_wp_attachment_image_alt', 'Alt Text', []),
			$bp_modified,
			bp_taxonomy('bp-image-categories', 'image-categories', 'Categories', []),
			bp_taxonomy('bp-image-tags', 'image-tags', 'Tags', []),

		[
			'bp-media_parent' => [
				'type' => 'bp-media_parent',
				'label' => 'Attached',
			],

			'bp-size' => [
				'type' => 'bp-media_dimensions',
				'label' => 'Size',
				'sortable' => true,
			],
		],
	)
]);


/*--------------------------------------------------------------
# Default For Unconfigured Custom Post Types
--------------------------------------------------------------*/
// Any public CPT nobody configured above (or in functions-site.php / a module) gets the
// Pages layout instead of WP's bare Title/Date table. Top/Bottom are left off — those boxes
// only exist on page/post/landing/service-areas. Runs at admin_init 999 so site and module
// configs (admin_init 10/20) have already claimed their types.
//
// Opt a type out per site:
//   add_filter('bp_admin_columns_default', fn($cols, $pt) => $pt === 'videos' ? false : $cols, 10, 2);
add_action('admin_init', function() use ($bp_id, $bp_title, $bp_modified, $bp_order, $bp_attachments) {

	// Plugins with their own list tables
	$skip = ['product', 'shop_order', 'shop_coupon'];

	foreach (get_post_types(['public' => true, '_builtin' => false, 'show_ui' => true]) as $pt) {

		if (isset($GLOBALS['bp_admin_columns_types'][$pt]) || in_array($pt, $skip, true)) continue;

		// Taxonomies registered with show_admin_column keep their column (filterable + inline edit)
		$taxCols = [];
		foreach (get_object_taxonomies($pt, 'objects') as $tax) {
			if (!empty($tax->show_admin_column) && !empty($tax->show_ui)) $taxCols += bp_taxonomy('bp-tax-' . $tax->name, $tax->name, $tax->labels->name);
		}

		$cols = apply_filters('bp_admin_columns_default', array_merge(
			$bp_id,
			$bp_title,
			$bp_modified,
			post_type_supports($pt, 'page-attributes') ? $bp_order : [],
			$taxCols,
			$bp_attachments
		), $pt);

		if ($cols) bp_admin_columns(['post_type' => $pt, 'columns' => $cols]);
	}

}, 999);


/*--------------------------------------------------------------
# jobsite_geo-services Taxonomy — Custom Columns & Layout
--------------------------------------------------------------*/

// Replace default columns with Name, Intro, Map Caption, Count
add_filter( 'manage_edit-jobsite_geo-services_columns', function( $columns ) {
	return [
		'cb'               => $columns['cb'] ?? '<input type="checkbox" />',
		'name'             => __( 'Name' ),
		'bp_service_intro' => __( 'Intro' ),
		'bp_map_caption'   => __( 'Map Caption' ),
		'posts'            => __( 'Count' ),
	];
}, 20 );

// Populate custom columns with inline edit UI
add_filter( 'manage_jobsite_geo-services_custom_column', function( $content, $column, $term_id ) {

	if ( $column === 'bp_service_intro' ) {
		$intro       = get_term_meta( $term_id, 'bp_geo_service_intro', true );
		$edit_nonce  = wp_create_nonce( 'bp_geo_edit_term_meta_' . $term_id );
		$regen_nonce = wp_create_nonce( 'bp_geo_regen_term_intro_' . $term_id );
		$display = $intro
			? '<div class="bp-geo-display" style="color:#444;font-size:12px;line-height:1.5;">' . wp_kses_post( $intro ) . '</div>'
			: '<div class="bp-geo-display" style="color:#bbb;">—</div>';
		return $display
			. '<textarea class="bp-geo-editor" data-meta="bp_geo_service_intro" data-term="' . $term_id . '" data-nonce="' . esc_attr( $edit_nonce ) . '" style="display:none;width:100%;min-height:220px;font-size:12px;font-family:monospace;" rows="12">' . esc_textarea( $intro ) . '</textarea>'
			. '<div class="bp-geo-actions" style="margin-top:5px;">'
			. '<button type="button" class="button button-small bp-geo-edit-btn">Edit</button>'
			. '<button type="button" class="button button-small bp-geo-regen-btn" data-term="' . $term_id . '" data-nonce="' . esc_attr( $regen_nonce ) . '" style="margin-left:4px;">Regenerate</button>'
			. '<button type="button" class="button button-primary button-small bp-geo-save-btn" style="display:none;margin-right:4px;">Save</button>'
			. '<button type="button" class="button button-small bp-geo-cancel-btn" style="display:none;">Cancel</button>'
			. '<span class="bp-geo-status" style="font-size:11px;margin-left:8px;color:#555;"></span>'
			. '</div>';
	}

	if ( $column === 'bp_map_caption' ) {
		$caption     = get_term_meta( $term_id, 'bp_geo_map_caption', true );
		$edit_nonce  = wp_create_nonce( 'bp_geo_edit_term_meta_' . $term_id );
		$regen_nonce = wp_create_nonce( 'bp_geo_regen_term_intro_' . $term_id );
		$display = $caption
			? '<div class="bp-geo-display" style="font-size:12px;">' . esc_html( $caption ) . '</div>'
			: '<div class="bp-geo-display" style="color:#bbb;">—</div>';
		return $display
			. '<input type="text" class="bp-geo-editor" data-meta="bp_geo_map_caption" data-term="' . $term_id . '" data-nonce="' . esc_attr( $edit_nonce ) . '" value="' . esc_attr( $caption ) . '" style="display:none;width:100%;font-size:12px;">'
			. '<div class="bp-geo-actions" style="margin-top:5px;">'
			. '<button type="button" class="button button-small bp-geo-edit-btn">Edit</button>'
			. '<button type="button" class="button button-small bp-geo-regen-btn" data-term="' . $term_id . '" data-nonce="' . esc_attr( $regen_nonce ) . '" style="margin-left:4px;">Regenerate</button>'
			. '<button type="button" class="button button-primary button-small bp-geo-save-btn" style="display:none;margin-right:4px;">Save</button>'
			. '<button type="button" class="button button-small bp-geo-cancel-btn" style="display:none;">Cancel</button>'
			. '<span class="bp-geo-status" style="font-size:11px;margin-left:8px;color:#555;"></span>'
			. '</div>';
	}

	return $content;
}, 10, 3 );

// AJAX handler — save either meta field
add_action( 'wp_ajax_bp_geo_save_term_meta', function() {
	$term_id  = intval( $_POST['term_id'] ?? 0 );
	$meta_key = sanitize_key( $_POST['meta_key'] ?? '' );

	if ( ! check_ajax_referer( 'bp_geo_edit_term_meta_' . $term_id, 'nonce', false ) ) {
		wp_send_json_error( 'Invalid nonce.' );
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions.' );
	}
	if ( ! in_array( $meta_key, [ 'bp_geo_service_intro', 'bp_geo_map_caption' ], true ) ) {
		wp_send_json_error( 'Invalid meta key.' );
	}

	$value = $_POST['value'] ?? '';
	$value = ( $meta_key === 'bp_geo_service_intro' ) ? wp_kses_post( $value ) : sanitize_text_field( $value );

	update_term_meta( $term_id, $meta_key, $value );
	wp_send_json_success( [ 'value' => $value ] );
} );

// AJAX handler — regenerate intro + map caption via AI
add_action( 'wp_ajax_bp_geo_regen_term_intro', function() {
	$term_id = intval( $_POST['term_id'] ?? 0 );

	if ( ! check_ajax_referer( 'bp_geo_regen_term_intro_' . $term_id, 'nonce', false ) ) {
		wp_send_json_error( 'Invalid nonce.' );
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Insufficient permissions.' );
	}

	$result = bp_geo_generate_term_intro( $term_id );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result->get_error_message() );
	}

	wp_send_json_success( [
		'intro'   => $result,
		'caption' => get_term_meta( $term_id, 'bp_geo_map_caption', true ),
	] );
} );

// Layout CSS + inline-edit JS — only on this taxonomy screen
add_action( 'admin_head', function() {
	$screen = get_current_screen();
	if ( ! $screen || $screen->id !== 'edit-jobsite_geo-services' ) return;
	?>
	<style>
		.col-wrap { display: flex; flex-direction: column; }
		.col-wrap .col-left  { width: 100%; float: none; margin-bottom: 24px; }
		.col-wrap .col-right { width: 100%; float: none; }
		.column-bp_service_intro { width: 40%; }
		.column-bp_map_caption   { width: 28%; }
		.column-posts            { width: 60px; text-align: center; }
	</style>
	<script>
	document.addEventListener('DOMContentLoaded', function () {

		// Regenerate button — updates both intro and caption cells
		document.querySelectorAll('.bp-geo-regen-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var row         = btn.closest('tr');
				var introCell   = row.querySelector('.column-bp_service_intro');
				var captionCell = row.querySelector('.column-bp_map_caption');
				var status      = btn.closest('.bp-geo-actions').querySelector('.bp-geo-status');

				btn.disabled       = true;
				status.style.color = '#555';
				status.textContent = 'Regenerating…';

				fetch(ajaxurl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({
						action:  'bp_geo_regen_term_intro',
						term_id: btn.dataset.term,
						nonce:   btn.dataset.nonce
					})
				})
				.then(function (r) { return r.json(); })
				.then(function (data) {
					if (data.success) {
						// Update intro cell
						var introDisplay = introCell.querySelector('.bp-geo-display');
						var introEditor  = introCell.querySelector('.bp-geo-editor');
						introDisplay.innerHTML = data.data.intro || '<span style="color:#bbb;">—</span>';
						if (introEditor) introEditor.value = data.data.intro || '';

						// Update caption cell
						var captionDisplay = captionCell.querySelector('.bp-geo-display');
						var captionEditor  = captionCell.querySelector('.bp-geo-editor');
						captionDisplay.textContent = data.data.caption || '—';
						captionDisplay.style.color = data.data.caption ? '' : '#bbb';
						if (captionEditor) captionEditor.value = data.data.caption || '';

						status.style.color = '#2e7d32';
						status.textContent = '✓ Done';
						setTimeout(function () { status.textContent = ''; }, 4000);
					} else {
						status.style.color = '#c62828';
						status.textContent = '✗ ' + (data.data || 'Error');
					}
					btn.disabled = false;
				})
				.catch(function () {
					status.style.color = '#c62828';
					status.textContent = '✗ Request failed.';
					btn.disabled       = false;
				});
			});
		});

		document.querySelectorAll('.bp-geo-actions').forEach(function (actions) {
			var cell     = actions.closest('td');
			var display  = cell.querySelector('.bp-geo-display');
			var editor   = cell.querySelector('.bp-geo-editor');
			var editBtn  = actions.querySelector('.bp-geo-edit-btn');
			var saveBtn  = actions.querySelector('.bp-geo-save-btn');
			var cancelBtn= actions.querySelector('.bp-geo-cancel-btn');
			var status   = actions.querySelector('.bp-geo-status');

			editBtn.addEventListener('click', function () {
				display.style.display  = 'none';
				editor.style.display   = '';
				editBtn.style.display  = 'none';
				saveBtn.style.display  = '';
				cancelBtn.style.display= '';
				editor.focus();
			});

			cancelBtn.addEventListener('click', function () {
				editor.style.display   = 'none';
				display.style.display  = '';
				editBtn.style.display  = '';
				saveBtn.style.display  = 'none';
				cancelBtn.style.display= 'none';
				status.textContent     = '';
			});

			saveBtn.addEventListener('click', function () {
				saveBtn.disabled   = true;
				status.style.color = '#555';
				status.textContent = 'Saving…';

				fetch(ajaxurl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({
						action:   'bp_geo_save_term_meta',
						term_id:  editor.dataset.term,
						meta_key: editor.dataset.meta,
						nonce:    editor.dataset.nonce,
						value:    editor.value
					})
				})
				.then(function (r) { return r.json(); })
				.then(function (data) {
					if (data.success) {
						if (editor.dataset.meta === 'bp_geo_service_intro') {
							display.innerHTML = data.data.value || '<span style="color:#bbb;">—</span>';
						} else {
							display.textContent = data.data.value || '—';
							display.style.color = data.data.value ? '' : '#bbb';
						}
						editor.value           = data.data.value;
						editor.style.display   = 'none';
						display.style.display  = '';
						editBtn.style.display  = '';
						saveBtn.style.display  = 'none';
						cancelBtn.style.display= 'none';
						status.style.color     = '#2e7d32';
						status.textContent     = '✓ Saved';
						setTimeout(function () { status.textContent = ''; }, 3000);
					} else {
						status.style.color = '#c62828';
						status.textContent = '✗ ' + (data.data || 'Error');
					}
					saveBtn.disabled = false;
				})
				.catch(function () {
					status.style.color = '#c62828';
					status.textContent = '✗ Request failed.';
					saveBtn.disabled   = false;
				});
			});
		});
	});
	</script>
	<?php
} );

