/* The Text screen: one searchable list of every customer-facing string; plain JS, no build step. */
( function () {
	'use strict';
	var cfg = window.salesigniterText || {};
	var L = cfg.i18n || {};
	var root = document.querySelector( '#sit-screen .sit-app' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var PAGE = 50;
	var S = { data: null, locale: '', q: norm( String( cfg.q || '' ).trim() ), area: '', plugin: cfg.plugin || '', changed: false, shown: PAGE, edits: {}, notes: {} };

	function el( tag, attrs, kids ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			if ( k === 'text' ) {
				n.textContent = attrs[ k ];
			} else if ( k.indexOf( 'on' ) === 0 ) {
				n.addEventListener( k.slice( 2 ), attrs[ k ] );
			} else if ( attrs[ k ] !== null && attrs[ k ] !== undefined && attrs[ k ] !== false ) {
				n.setAttribute( k, attrs[ k ] === true ? '' : attrs[ k ] );
			}
		} );
		( kids || [] ).forEach( function ( k ) {
			if ( k ) {
				n.appendChild( typeof k === 'string' ? document.createTextNode( k ) : k );
			}
		} );
		return n;
	}
	function fmt( s ) {
		var a = Array.prototype.slice.call( arguments, 1 ), i = 0;
		return String( s ).replace( /%(\d+)\$[sd]|%[sd]/g, function ( m, n ) {
			return n ? a[ n - 1 ] : a[ i++ ];
		} );
	}
	function norm( s ) {
		return String( s || '' ).toLowerCase().normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' );
	}
	function api( path, opts ) {
		return wp.apiFetch( Object.assign( { path: '/' + cfg.ns + path }, opts || {} ) );
	}
	function saved( id ) {
		return S.data.saved[ id ];
	}
	function value( id ) {
		return Object.prototype.hasOwnProperty.call( S.edits, id ) ? S.edits[ id ] : saved( id );
	}
	function filled( v ) {
		return Array.isArray( v ) ? v.join( '' ).trim() !== '' : !! ( v && String( v ).trim() );
	}

	function load( locale ) {
		root.innerHTML = '';
		root.appendChild( el( 'p', { 'class': 'sit-loading', text: L.loading || '…' } ) );
		api( '/strings' + ( locale ? '?locale=' + encodeURIComponent( locale ) : '' ) ).then( function ( d ) {
			d.saved = d.saved || {};
			d.rows.forEach( function ( r ) {
				r._q = norm( [ r.text, r.plural, r.ctx, Array.isArray( r.cur ) ? r.cur.join( ' ' ) : r.cur ].join( ' ' ) );
			} );
			S.data = d;
			S.locale = d.locale;
			S.edits = {};
			S.notes = {};
			draw();
		} ).catch( function () {
			root.innerHTML = '';
			root.appendChild( el( 'p', { 'class': 'notice notice-error sit-error', text: L.error } ) );
		} );
	}

	function matches( r ) {
		if ( S.area && r.areas.indexOf( S.area ) < 0 ) {
			return false;
		}
		if ( S.plugin && r.domains.indexOf( S.plugin ) < 0 ) {
			return false;
		}
		if ( S.changed && ! filled( value( r.id ) ) ) {
			return false;
		}
		if ( S.q ) {
			var v = value( r.id );
			return ( r._q + ' ' + norm( Array.isArray( v ) ? v.join( ' ' ) : v ) ).indexOf( S.q ) >= 0;
		}
		return true;
	}

	function changedCount() {
		return S.data.rows.filter( function ( r ) {
			return filled( value( r.id ) );
		} ).length;
	}

	function toolbar() {
		var d = S.data, bar = el( 'div', { 'class': 'sit-toolbar' } );
		if ( d.locales.length > 1 ) {
			var sel = el( 'select', { 'aria-label': L.language, onchange: function () {
				if ( Object.keys( S.edits ).length && ! window.confirm( L.leave ) ) {
					sel.value = S.locale;
					return;
				}
				load( sel.value );
			} } );
			d.locales.forEach( function ( l ) {
				sel.appendChild( el( 'option', { value: l.code, selected: l.code === S.locale, text: l.label } ) );
			} );
			bar.appendChild( el( 'label', { 'class': 'sit-lang' }, [ L.language + ' ', sel ] ) );
		}
		var q = el( 'input', { type: 'search', 'class': 'sit-search', placeholder: L.search, 'aria-label': L.search, value: cfg.q || S.q } );
		q.addEventListener( 'input', function () {
			S.q = norm( q.value.trim() );
			S.shown = PAGE;
			list();
		} );
		bar.appendChild( q );
		var plugins = Object.keys( d.plugins );
		if ( plugins.length > 1 ) {
			var ps = el( 'select', { 'aria-label': L.allPlugins, onchange: function () {
				S.plugin = ps.value;
				S.shown = PAGE;
				list();
			} } );
			ps.appendChild( el( 'option', { value: '', text: L.allPlugins } ) );
			plugins.forEach( function ( p ) {
				ps.appendChild( el( 'option', { value: p, selected: p === S.plugin, text: d.plugins[ p ] } ) );
			} );
			bar.appendChild( ps );
		}
		var chg = el( 'label', { 'class': 'sit-changed' } );
		var box = el( 'input', { type: 'checkbox', checked: S.changed, onchange: function () {
			S.changed = box.checked;
			S.shown = PAGE;
			list();
		} } );
		chg.appendChild( box );
		chg.appendChild( el( 'span', { 'class': 'sit-changed-label', text: fmt( L.changedOnly, changedCount() ) } ) );
		bar.appendChild( chg );
		bar.appendChild( el( 'button', { type: 'button', 'class': 'button', text: L['export'], onclick: doExport } ) );
		var file = el( 'input', { type: 'file', accept: '.json,application/json', hidden: true, onchange: function () {
			if ( file.files[ 0 ] ) {
				file.files[ 0 ].text().then( doImport );
			}
			file.value = '';
		} } );
		bar.appendChild( file );
		bar.appendChild( el( 'button', { type: 'button', 'class': 'button', text: L['import'], onclick: function () {
			file.click();
		} } ) );
		var chips = el( 'div', { 'class': 'sit-areas', role: 'group' } );
		var used = {};
		d.rows.forEach( function ( r ) {
			r.areas.forEach( function ( a ) {
				used[ a ] = 1;
			} );
		} );
		[ [ '', L.all ] ].concat( Object.keys( d.areas ).filter( function ( a ) {
			return used[ a ];
		} ).map( function ( a ) {
			return [ a, d.areas[ a ] ];
		} ) ).forEach( function ( a ) {
			chips.appendChild( el( 'button', { type: 'button', 'class': 'sit-chip', 'aria-pressed': S.area === a[ 0 ] ? 'true' : 'false', text: a[ 1 ], onclick: function () {
				S.area = a[ 0 ];
				S.shown = PAGE;
				draw();
			} } ) );
		} );
		return el( 'div', {}, [ bar, chips ] );
	}

	function input( r, i, v ) {
		var long = ( r.plural || r.text ).length > 70 || /\n/.test( r.text );
		var n = el( long ? 'textarea' : 'input', { 'class': 'sit-input', rows: long ? 3 : null, type: long ? null : 'text', 'aria-label': L.yours + ( i === null ? '' : ' ' + fmt( L.form, S.data.plural[ i ] ) ), placeholder: i === null ? ( Array.isArray( r.cur ) ? r.cur[ 0 ] : r.cur ) : ( r.cur[ i ] || '' ) } );
		n.value = v || '';
		n.addEventListener( 'input', function () {
			var cur = value( r.id ), next;
			if ( i === null ) {
				next = n.value;
			} else {
				next = Array.isArray( cur ) ? cur.slice() : S.data.plural.map( function () {
					return '';
				} );
				next[ i ] = n.value;
			}
			S.edits[ r.id ] = next;
			delete S.notes[ r.id ];
			bar();
		} );
		return n;
	}

	function row( r ) {
		var src = el( 'div', { 'class': 'sit-src' }, [ el( 'div', { 'class': 'sit-text', text: r.plural ? r.text + ' / ' + r.plural : r.text } ) ] );
		var cur = Array.isArray( r.cur ) ? r.cur.join( ' / ' ) : r.cur;
		if ( cur && cur !== ( r.plural ? r.text + ' / ' + r.plural : r.text ) ) {
			src.appendChild( el( 'div', { 'class': 'sit-cur', text: cur } ) );
		}
		if ( r.ctx || r.note ) {
			src.appendChild( el( 'div', { 'class': 'sit-caption', text: [ r.ctx, r.note ].filter( Boolean ).join( ': ' ) } ) );
		}
		var meta = r.areas.map( function ( a ) {
			return S.data.areas[ a ] || a;
		} ).concat( r.domains.map( function ( p ) {
			return S.data.plugins[ p ] || p;
		} ) );
		if ( r.uses > 1 ) {
			meta.push( fmt( L.uses, r.uses ) );
		}
		src.appendChild( el( 'div', { 'class': 'sit-meta', text: meta.join( ' · ' ) } ) );
		var edit = el( 'div', { 'class': 'sit-edit' } );
		if ( r.owner && r.owner.all ) {
			edit.appendChild( el( 'a', { href: r.owner.url, text: fmt( L.ownerAll, r.owner.where ) + ' →' } ) );
			if ( r.owner.value ) {
				edit.appendChild( el( 'div', { 'class': 'sit-caption', text: fmt( L.ownerValue, r.owner.value ) } ) );
			}
		} else {
			var v = value( r.id );
			if ( r.plural ) {
				S.data.plural.forEach( function ( ex, i ) {
					edit.appendChild( el( 'label', { 'class': 'sit-form' }, [ el( 'span', { text: fmt( L.form, ex ) } ), input( r, i, Array.isArray( v ) ? v[ i ] : '' ) ] ) );
				} );
			} else {
				edit.appendChild( input( r, null, v ) );
			}
			if ( r.owner ) {
				var parts = String( L.ownerSome ).split( '%s' );
				edit.appendChild( el( 'div', { 'class': 'sit-caption' }, [ parts[ 0 ], r.owner.url ? el( 'a', { href: r.owner.url, text: r.owner.where } ) : r.owner.where, parts.slice( 1 ).join( '%s' ) ] ) );
			}
			if ( filled( v ) ) {
				edit.appendChild( el( 'button', { type: 'button', 'class': 'button-link sit-reset', text: L.reset, onclick: function () {
					S.edits[ r.id ] = r.plural ? [] : '';
					list();
					bar();
				} } ) );
			}
			var note = S.notes[ r.id ];
			if ( note ) {
				( note.errors || [] ).forEach( function ( m ) {
					edit.appendChild( el( 'div', { 'class': 'sit-err', text: m } ) );
				} );
				( note.warnings || [] ).forEach( function ( m ) {
					edit.appendChild( el( 'div', { 'class': 'sit-warn', text: m } ) );
				} );
			}
		}
		return el( 'div', { 'class': 'sit-row' + ( filled( value( r.id ) ) ? ' sit-is-changed' : '' ), 'data-id': r.id, 'data-sib-search-item': true }, [ src, edit ] );
	}

	var listEl, barEl, msgEl;
	function list() {
		var hits = S.data.rows.filter( matches );
		listEl.innerHTML = '';
		if ( ! hits.length ) {
			listEl.appendChild( el( 'p', { 'class': 'sit-none', text: L.none } ) );
			return;
		}
		hits.slice( 0, S.shown ).forEach( function ( r ) {
			listEl.appendChild( row( r ) );
		} );
		var foot = el( 'div', { 'class': 'sit-foot' }, [ el( 'span', { text: fmt( L.count, Math.min( S.shown, hits.length ), hits.length ) } ) ] );
		if ( hits.length > S.shown ) {
			foot.appendChild( el( 'button', { type: 'button', 'class': 'button', text: L.more, onclick: function () {
				S.shown += PAGE;
				list();
			} } ) );
		}
		listEl.appendChild( foot );
	}

	function bar() {
		var n = Object.keys( S.edits ).length;
		barEl.querySelector( '.sit-unsaved' ).textContent = n ? fmt( L.unsaved, n ) : '';
		barEl.querySelector( 'button' ).disabled = ! n;
		var lbl = root.querySelector( '.sit-changed-label' );
		if ( lbl ) {
			lbl.textContent = fmt( L.changedOnly, changedCount() );
		}
	}

	function save() {
		var changes = {};
		Object.keys( S.edits ).forEach( function ( id ) {
			changes[ id ] = S.edits[ id ];
		} );
		barEl.querySelector( 'button' ).disabled = true;
		api( '/save', { method: 'POST', data: { locale: S.locale, changes: changes } } ).then( function ( res ) {
			var errs = res.errors || {}, warns = res.warnings || {};
			Object.keys( changes ).forEach( function ( id ) {
				if ( ! errs[ id ] ) {
					var v = changes[ id ];
					if ( filled( v ) ) {
						S.data.saved[ id ] = v;
					} else {
						delete S.data.saved[ id ];
					}
					delete S.edits[ id ];
				}
				S.notes[ id ] = { errors: errs[ id ] || [], warnings: warns[ id ] || [] };
			} );
			var m = [ 1 === res.saved ? L.savedOne : fmt( L.saved, res.saved ) ];
			m.push( res.purged && res.purged.length ? fmt( L.purged, res.purged.join( ', ' ) ) : L.purgeHint );
			if ( Object.keys( errs ).length ) {
				m.push( L.notSaved );
			}
			msgEl.textContent = m.join( ' ' );
			msgEl.className = 'sit-msg notice ' + ( Object.keys( errs ).length ? 'notice-warning' : 'notice-success' );
			list();
			bar();
		} ).catch( function ( e ) {
			msgEl.textContent = ( e && e.message ) || L.error;
			msgEl.className = 'sit-msg notice notice-error';
			bar();
		} );
	}

	function doExport() {
		var all = S.data.locales.length > 1 && window.confirm( L.allLanguages + '?' );
		api( '/export?locale=' + encodeURIComponent( all ? 'all' : S.locale ) ).then( function ( d ) {
			var a = el( 'a', { href: URL.createObjectURL( new Blob( [ JSON.stringify( d, null, 2 ) ], { type: 'application/json' } ) ), download: 'shop-text-' + ( all ? 'all' : S.locale ) + '.json' } );
			document.body.appendChild( a );
			a.click();
			a.remove();
		} );
	}

	function doImport( text ) {
		api( '/import', { method: 'POST', data: { data: text, apply: false } } ).then( function ( p ) {
			var c = p.counts, box = el( 'div', { 'class': 'sit-import notice notice-info' } );
			box.appendChild( el( 'p', {}, [ el( 'strong', { text: L.importTitle + ': ' } ), fmt( L.preview, c[ 'new' ], c.changed, c.unchanged, c.unknown, c.refused ) ] ) );
			[ [ 'merge', L.merge ], [ 'replace', L.replace ] ].forEach( function ( m ) {
				box.appendChild( el( 'button', { type: 'button', 'class': 'button' + ( m[ 0 ] === 'merge' ? ' button-primary' : '' ), text: m[ 1 ], onclick: function () {
					api( '/import', { method: 'POST', data: { data: text, apply: true, mode: m[ 0 ] } } ).then( function () {
						load( S.locale );
					} );
				} } ) );
				box.appendChild( document.createTextNode( ' ' ) );
			} );
			box.appendChild( el( 'button', { type: 'button', 'class': 'button-link', text: L.cancel, onclick: function () {
				box.remove();
			} } ) );
			root.insertBefore( box, root.firstChild.nextSibling );
		} ).catch( function ( e ) {
			window.alert( ( e && e.message ) || L.error );
		} );
	}

	function draw() {
		root.innerHTML = '';
		root.appendChild( toolbar() );
		msgEl = el( 'div', { 'class': 'sit-msg', role: 'status' } );
		listEl = el( 'div', { 'class': 'sit-list' } );
		barEl = el( 'div', { 'class': 'sit-savebar' }, [ el( 'button', { type: 'button', 'class': 'button button-primary', text: L.save, disabled: true, onclick: save } ), el( 'span', { 'class': 'sit-unsaved' } ) ] );
		root.appendChild( msgEl );
		root.appendChild( listEl );
		root.appendChild( barEl );
		list();
		bar();
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( Object.keys( S.edits ).length ) {
			e.preventDefault();
			e.returnValue = L.leave;
		}
	} );

	// The Settings page prints every tab at once: load the list the first time this one is on screen.
	if ( window.IntersectionObserver ) {
		var seen = new IntersectionObserver( function ( entries ) {
			if ( entries.some( function ( en ) {
				return en.isIntersecting;
			} ) ) {
				seen.disconnect();
				load( '' );
			}
		} );
		seen.observe( root );
	} else {
		load( '' );
	}
}() );
