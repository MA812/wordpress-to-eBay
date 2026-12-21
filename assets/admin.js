/* global jQuery, wcecAdmin */
( function ( $ ) {
	'use strict';

	var t = wcecAdmin.i18n;

	function post( action, data ) {
		return $.post( wcecAdmin.ajaxUrl, $.extend( { action: action, nonce: wcecAdmin.nonce }, data ) );
	}

	function esc( text ) {
		return $( '<div>' ).text( text == null ? '' : String( text ) ).html();
	}

	// Copy read-only fields (callback URLs) on click.
	$( document ).on( 'click', '.wcec-copy', function () {
		var $input = $( this );
		$input.trigger( 'select' );
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( $input.val() ).then( function () {
				var $tip = $( '<span class="wcec-copied">' + esc( t.copied ) + '</span>' ).insertAfter( $input );
				setTimeout( function () { $tip.remove(); }, 1500 );
			} );
		}
	} );

	// Title character counter.
	function updateCounter( $input ) {
		var max = parseInt( $input.data( 'max' ), 10 ) || 80;
		var len = ( $input.val() || '' ).length;
		$input.siblings( '.wcec-counter' ).text( len + ' / ' + max + ' ' + t.chars ).toggleClass( 'wcec-over', len > max );
	}
	$( '.wcec-count' ).each( function () { updateCounter( $( this ) ); } );
	$( document ).on( 'input', '.wcec-count', function () { updateCounter( $( this ) ); } );

	// Category suggestions from the eBay title (or product name).
	$( document ).on( 'click', '.wcec-suggest', function () {
		var q = $( '#wcec_title' ).val() || $( '#title' ).val() || $( '#wcec_title' ).attr( 'placeholder' ) || '';
		var $box = $( '.wcec-suggestions' ).html( '<p class="description">' + esc( t.searching ) + '</p>' );
		post( 'wcec_category_suggest', { q: q } ).done( function ( res ) {
			if ( ! res.success ) {
				$box.html( '<p class="wcec-error">' + esc( res.data && res.data.message ) + '</p>' );
				return;
			}
			if ( ! res.data.length ) {
				$box.html( '<p class="description">' + esc( t.noResult ) + '</p>' );
				return;
			}
			var html = '<ul>';
			$.each( res.data, function ( i, c ) {
				html += '<li><a href="#" data-id="' + esc( c.id ) + '"><code>' + esc( c.id ) + '</code> ' + esc( c.path ) + '</a></li>';
			} );
			$box.html( html + '</ul>' );
		} ).fail( function () {
			$box.html( '' );
		} );
	} );

	$( document ).on( 'click', '.wcec-suggestions a', function ( e ) {
		e.preventDefault();
		$( '#wcec_category_id' ).val( $( this ).data( 'id' ) ).trigger( 'change' );
		$( '.wcec-suggestions' ).empty();
	} );

	// Item specifics rows.
	function aspectRow( name, value, info ) {
		var listId = '';
		var extra = '';
		if ( info && info.values && info.values.length ) {
			listId = 'wcec-dl-' + Math.random().toString( 36 ).slice( 2 );
			extra = '<datalist id="' + listId + '">' + $.map( info.values, function ( v ) {
				return '<option value="' + esc( v ) + '"></option>';
			} ).join( '' ) + '</datalist>';
		}
		var badge = info && info.required ? ' <span class="wcec-req">' + esc( t.required ) + '</span>' : '';
		return $(
			'<tr>' +
				'<td><input type="text" name="wcec_aspect_name[]" value="' + esc( name ) + '" placeholder="Brand">' + badge + '</td>' +
				'<td><input type="text" name="wcec_aspect_value[]" value="' + esc( value ) + '" placeholder="' + esc( info && info.values && info.values.length ? info.values[ 0 ] : '' ) + '"' + ( listId ? ' list="' + listId + '"' : '' ) + '>' + extra + '</td>' +
				'<td><button type="button" class="button-link wcec-remove-aspect" aria-label="' + esc( t.remove ) + '">×</button></td>' +
			'</tr>'
		);
	}

	$( document ).on( 'click', '.wcec-add-aspect', function () {
		$( '.wcec-aspects tbody' ).append( aspectRow( '', '', null ) );
	} );

	$( document ).on( 'click', '.wcec-remove-aspect', function () {
		$( this ).closest( 'tr' ).remove();
	} );

	$( document ).on( 'click', '.wcec-load-aspects', function () {
		var category = $( '#wcec_category_id' ).val() || ( $( '#wcec_category_id' ).attr( 'placeholder' ) || '' ).replace( /\D/g, '' );
		if ( ! category ) {
			window.alert( t.needCategory );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		var $help = $( '.wcec-aspects-help' );
		$help.siblings( '.wcec-error' ).remove();
		var original = $help.data( 'original' ) || $help.text();
		$help.data( 'original', original ).text( t.loading );
		post( 'wcec_category_aspects', { category_id: category } ).done( function ( res ) {
			$help.text( original );
			if ( ! res.success ) {
				$help.after( '<p class="wcec-error">' + esc( res.data && res.data.message ) + '</p>' );
				return;
			}
			var existing = {};
			$( '.wcec-aspects input[name="wcec_aspect_name[]"]' ).each( function () {
				existing[ $( this ).val().toLowerCase() ] = true;
			} );
			$.each( res.data, function ( i, a ) {
				if ( ! a.name || existing[ a.name.toLowerCase() ] ) {
					return;
				}
				$( '.wcec-aspects tbody' ).append( aspectRow( a.name, '', a ) );
			} );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	// Publish / update / end buttons.
	$( document ).on( 'click', '.wcec-action', function () {
		var $btn = $( this );
		var $box = $btn.closest( '.wcec-box' );
		if ( 'end' === $btn.data( 'do' ) && ! window.confirm( t.confirmEnd ) ) {
			return;
		}
		$box.find( '.wcec-action' ).prop( 'disabled', true );
		var $result = $box.find( '.wcec-result' ).html( '<p class="description"><span class="spinner is-active" style="float:none;margin:0 4px 0 0"></span>' + esc( t.working ) + '</p>' );
		post( 'wcec_product_action', { product_id: $box.data( 'product' ), do: $btn.data( 'do' ), anyway: $btn.data( 'anyway' ) ? 1 : 0 } ).done( function ( res ) {
			if ( ! res.success ) {
				var err = '<div class="wcec-error">' + esc( res.data && res.data.message ) + '</div>';
				// Selling limit warning: nothing was sent, offer to send anyway.
				if ( res.data && res.data.limit ) {
					err += '<p><button type="button" class="button wcec-action" data-do="publish" data-anyway="1">' + esc( t.anyway ) + '</button></p>';
				}
				$result.html( err );
				$box.find( '.wcec-action' ).prop( 'disabled', false );
				return;
			}
			var html = '<div class="wcec-success">' + esc( res.data.message );
			if ( res.data.url ) {
				html += ' <a href="' + esc( res.data.url ) + '" target="_blank" rel="noopener">↗</a>';
			}
			html += '</div>';
			if ( res.data.warnings && res.data.warnings.length ) {
				html += '<ul class="wcec-warnings"><li>' + $.map( res.data.warnings, esc ).join( '</li><li>' ) + '</li></ul>';
			}
			$result.html( html );
			setTimeout( function () { window.location.reload(); }, res.data.warnings && res.data.warnings.length ? 5000 : 1500 );
		} ).fail( function ( xhr ) {
			$result.html( '<div class="wcec-error">HTTP ' + esc( xhr.status ) + '</div>' );
			$box.find( '.wcec-action' ).prop( 'disabled', false );
		} );
	} );
}( jQuery ) );
