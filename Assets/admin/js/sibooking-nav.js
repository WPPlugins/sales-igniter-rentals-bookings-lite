/**
 * The Rentals navigation (Admin\Nav\Nav): the top bar's dropdowns, the side column's fold and
 * phone toggle, the layout switch (Both / Top bar / Side menu, also in Screen Options) and
 * the Ctrl+K buttons. Everything is drawn by the server; this only adds behaviour, so the
 * page does not move when it runs.
 */
( function () {
	'use strict';

	var cfg  = window.sibNav || {};
	var wrap = document.getElementById( 'sibnav' );
	if ( ! wrap ) {
		return;
	}
	wrap.classList.add( 'sibnav-js' );
	var body = document.body;

	function save( data ) {
		if ( ! cfg.ajax || ! window.fetch ) {
			return;
		}
		var form = new FormData();
		form.append( 'action', 'sibooking_admin_nav' );
		form.append( 'nonce', cfg.nonce || '' );
		Object.keys( data ).forEach( function ( k ) {
			form.append( k, data[ k ] );
		} );
		window.fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: form } ).catch( function () {} );
	}

	/* ------------------------------------------------------------ dropdowns (disclosure pattern) */

	var open = null;

	function items( panel ) {
		return Array.prototype.slice.call( panel.querySelectorAll( 'a[href]' ) );
	}

	function close( focusButton ) {
		if ( ! open ) {
			return;
		}
		var btn = open;
		var panel = document.getElementById( btn.getAttribute( 'aria-controls' ) );
		btn.setAttribute( 'aria-expanded', 'false' );
		if ( panel ) {
			panel.hidden = true;
		}
		open = null;
		if ( focusButton ) {
			btn.focus();
		}
	}

	function show( btn, focusFirst ) {
		if ( open && open !== btn ) {
			close( false );
		}
		var panel = document.getElementById( btn.getAttribute( 'aria-controls' ) );
		if ( ! panel ) {
			return;
		}
		btn.setAttribute( 'aria-expanded', 'true' );
		panel.hidden = false;
		open = btn;
		if ( focusFirst ) {
			var list = items( panel );
			var here = panel.querySelector( '[aria-current="page"]' );
			( here || list[ 0 ] ) && ( here || list[ 0 ] ).focus();
		}
	}

	wrap.querySelectorAll( '.sibnav-dd > .sibnav-tn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			if ( btn.getAttribute( 'aria-expanded' ) === 'true' ) {
				close( false );
			} else {
				show( btn, false );
			}
		} );
		btn.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				show( btn, true );
			} else if ( e.key === 'Escape' ) {
				close( true );
			}
		} );
		var panel = document.getElementById( btn.getAttribute( 'aria-controls' ) );
		if ( ! panel ) {
			return;
		}
		panel.addEventListener( 'keydown', function ( e ) {
			var list = items( panel );
			var at = list.indexOf( document.activeElement );
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close( true );
			} else if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				list[ ( at + 1 ) % list.length ].focus();
			} else if ( e.key === 'ArrowUp' ) {
				e.preventDefault();
				list[ ( at - 1 + list.length ) % list.length ].focus();
			} else if ( e.key === 'Home' ) {
				e.preventDefault();
				list[ 0 ].focus();
			} else if ( e.key === 'End' ) {
				e.preventDefault();
				list[ list.length - 1 ].focus();
			}
		} );
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( open && ! open.parentNode.contains( e.target ) ) {
			close( false );
		}
	} );
	wrap.addEventListener( 'focusout', function ( e ) {
		if ( open && e.relatedTarget && ! open.parentNode.contains( e.relatedTarget ) ) {
			close( false );
		}
	} );

	/* ------------------------------------------------------------ the side column */

	var col = document.getElementById( 'sibnav-col' );
	var fold = wrap.querySelector( '.sibnav-fold' );
	if ( fold ) {
		fold.addEventListener( 'click', function () {
			var rail = ! body.classList.contains( 'sibnav-rail' );
			body.classList.toggle( 'sibnav-rail', rail );
			fold.setAttribute( 'aria-expanded', rail ? 'false' : 'true' );
			var label = rail ? ( cfg.i18n && cfg.i18n.show ) : ( cfg.i18n && cfg.i18n.hide );
			if ( label ) {
				fold.setAttribute( 'title', label );
				var sr = fold.querySelector( '.screen-reader-text' );
				if ( sr ) {
					sr.textContent = label;
				}
			}
			syncPrefs();
			save( { rail: rail ? '1' : '0' } );
		} );
	}
	var pages = wrap.querySelector( '.sibnav-pages' );
	if ( pages && col ) {
		pages.addEventListener( 'click', function () {
			var on = ! col.classList.contains( 'is-open' );
			col.classList.toggle( 'is-open', on );
			pages.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		} );
	}

	/* ------------------------------------------------------------ the layout switch */

	var MODES = [ 'both', 'm3', 'm1' ];

	function setMode( mode ) {
		if ( MODES.indexOf( mode ) < 0 ) {
			return;
		}
		close( false );
		MODES.forEach( function ( m ) {
			body.classList.toggle( 'sibnav-' + m, m === mode );
		} );
		document.querySelectorAll( '.sibnav-sw' ).forEach( function ( b ) {
			b.setAttribute( 'aria-pressed', b.getAttribute( 'data-mode' ) === mode ? 'true' : 'false' );
		} );
		syncPrefs();
	}

	function syncPrefs() {
		var mode = MODES.filter( function ( m ) {
			return body.classList.contains( 'sibnav-' + m );
		} )[ 0 ];
		document.querySelectorAll( 'input[name="sibnav_mode"]' ).forEach( function ( r ) {
			r.checked = r.value === mode;
		} );
		document.querySelectorAll( 'input[name="sibnav_rail"]' ).forEach( function ( c ) {
			c.checked = body.classList.contains( 'sibnav-rail' );
		} );
	}

	document.querySelectorAll( '.sibnav-switch' ).forEach( function ( form ) {
		form.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '.sibnav-sw' );
			if ( ! b ) {
				return;
			}
			e.preventDefault();
			var mode = b.getAttribute( 'data-mode' );
			setMode( mode );
			save( { mode: mode } );
			b.focus();
		} );
	} );
	document.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t.name === 'sibnav_mode' && t.checked ) {
			setMode( t.value );
			save( { mode: t.value } );
		} else if ( t.name === 'sibnav_rail' ) {
			body.classList.toggle( 'sibnav-rail', t.checked );
			if ( fold ) {
				fold.setAttribute( 'aria-expanded', t.checked ? 'false' : 'true' );
			}
			save( { rail: t.checked ? '1' : '0' } );
		}
	} );

	/* ------------------------------------------------------------ Ctrl+K */

	function palette() {
		var wp = window.wp;
		if ( ! wp || ! wp.data || ! wp.commands || ! wp.commands.store ) {
			return null;
		}
		var d = wp.data.dispatch( wp.commands.store );
		return d && d.open ? d : null;
	}
	if ( palette() ) {
		// the nav's buttons and any other page's (the Rentals dashboard's search)
		document.querySelectorAll( '[data-sibnav-palette]' ).forEach( function ( b ) {
			b.hidden = false;
			b.addEventListener( 'click', function () {
				var p = palette();
				if ( p ) {
					p.open();
				}
			} );
		} );
	}
}() );
