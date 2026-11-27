/*
 * The Senua Guard dashboard: one app, the same in every Senua Guard client (WordPress, Drupal, Joomla, Moodle,
 * Next.js), that shows the site's admin every judged submission from the install's own review log and lets them mark
 * one allowed or spam. It reads and marks the log through the JSON interface in README.md, which each client serves
 * from its platform's admin routes behind the platform's own sign-in.
 *
 * Configuration: a <script type="application/json" id="senua-guard-config"> holding
 *   { "api": "<the routes' base>", "nonce": "<the platform's request token>", "header": "<its header name>",
 *     "platform": "<name>", "counts": { "refused": n, ... } }
 * and a <div id="senua-guard-dashboard"> to draw in. xlsx.js is loaded first (the reports' downloads). Every text is
 * set with textContent: nothing a visitor typed is ever read as markup.
 *
 * Two tabs: Submissions (the log, filtered, and each post's detail and mark) and Reports (every post by day, week or
 * month, the visitors and forms that posted most, the surfaces and the refusals, with downloads).
 *
 * Copyright 2026 Senua AI Pty Ltd
 * SPDX-License-Identifier: Apache-2.0
 */
(function () {
	'use strict';

	var root = document.getElementById( 'senua-guard-dashboard' );
	var cfgEl = document.getElementById( 'senua-guard-config' );
	if ( ! root || ! cfgEl ) {
		return;
	}
	var cfg;
	try {
		cfg = JSON.parse( cfgEl.textContent );
	} catch ( e ) {
		return;
	}
	var SVG = 'http://www.w3.org/2000/svg';

	var VERDICTS = {
		allow: 'Allowed',
		block: 'Blocked',
		pass: 'Passed: no answer',
		pending: 'Waiting for Guard',
		hold: 'Held for review',
	};
	var VERDICT_CHOICES = { all: 'All', allow: 'Allowed', block: 'Blocked', hold: 'Held', pass: 'Passed', pending: 'Waiting' };
	var MARKS = { none: 'Not marked', allowed: 'Allowed by an admin', spam: 'Marked as spam' };
	var MARK_CHOICES = { all: 'Any', none: 'Not marked', allowed: 'Allowed', spam: 'Spam' };
	var REFUSALS = {
		missing: 'No token: no script ran on the page',
		malformed: 'A malformed token',
		forged: 'A forged token',
		expired: 'An expired token',
		replayed: 'A token used twice',
		honeypot: 'The hidden trap field filled',
	};
	var REASONS = {
		'keyed-request-pending': 'Guard was not asked: this version sends no form data off the site.',
		'no-answer': 'Guard did not answer in time; the submission went through.',
		moved: 'The visitor’s address changed since the form was opened. The submission was let through because this site lets such visitors through.',
	};
	// A post let through although its visitor's address changed, counted by the site only where its setting is on.
	var MOVED = 'Let through: address changed since the form was opened';
	// The chart's lines, one per verdict as the list's verdict filter has them; Blocked counts the posts refused before
	// landing with those Guard refused; Held counts the posts Guard blocked that the site could keep, which landed in the
	// site's own spam or moderation queue for review.
	var SERIES = [
		{ key: 'blocked', label: 'Blocked' },
		{ key: 'hold', label: 'Held' },
		{ key: 'allow', label: 'Allowed' },
		{ key: 'pass', label: 'Passed' },
		{ key: 'pending', label: 'Waiting' },
	];
	var DEFAULTS = {
		verdict: 'all',
		mark: 'all',
		from: '',
		to: '',
		visitor: '',
		target: '',
		lo: 0,
		hi: 100,
		page: 1,
		per: 25,
	};
	var REPORT_DEFAULTS = { unit: 'day', span: 30, from: '', to: '', hidden: '' };
	var SPANS = {
		day: [ [ 7, '7 days' ], [ 30, '30 days' ], [ 90, '90 days' ] ],
		week: [ [ 12, '12 weeks' ], [ 26, '26 weeks' ], [ 52, '52 weeks' ] ],
		month: [ [ 6, '6 months' ], [ 12, '12 months' ], [ 24, '24 months' ] ],
	};
	var STORE = 'senua-guard-dashboard';
	var saved = restore();
	var state = pick( DEFAULTS, saved.filters );
	var report = pick( REPORT_DEFAULTS, saved.report );
	var tab = saved.tab === 'reports' ? 'reports' : 'submissions';
	var selected = null;
	var latest = 0; // the newest list request: an older answer that arrives late is dropped.
	var latestReport = 0;
	var lastReport = null;

	// ---- helpers ---------------------------------------------------------------------------------------------------
	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text !== undefined && text !== null ) {
			n.textContent = String( text );
		}
		return n;
	}

	function svg( tag, attrs, text ) {
		var n = document.createElementNS( SVG, tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			n.setAttribute( k, String( attrs[ k ] ) );
		} );
		if ( text !== undefined ) {
			n.textContent = String( text );
		}
		return n;
	}

	function button( label, cls, onClick ) {
		var b = el( 'button', cls || 'sgd-btn', label );
		b.type = 'button';
		if ( onClick ) {
			b.addEventListener( 'click', onClick );
		}
		return b;
	}

	function enc( v ) {
		return encodeURIComponent( v );
	}

	function num( v ) {
		return Number( v || 0 ).toLocaleString();
	}

	// The keys of `defaults` taken from `from` where the types agree (a stored value of another shape is ignored).
	function pick( defaults, from ) {
		var out = Object.assign( {}, defaults );
		Object.keys( defaults ).forEach( function ( k ) {
			if ( from && typeof from[ k ] === typeof defaults[ k ] ) {
				out[ k ] = from[ k ];
			}
		} );
		return out;
	}

	// The tab and the filters this browser tab used last (a convenience: the page works the same without them).
	function restore() {
		try {
			var s = JSON.parse( window.sessionStorage.getItem( STORE ) || '{}' );
			return s && typeof s === 'object' ? s : {};
		} catch ( e ) {
			return {};
		}
	}

	function save() {
		try {
			window.sessionStorage.setItem( STORE, JSON.stringify( { tab: tab, filters: state, report: report } ) );
		} catch ( e ) {}
	}

	function call( path ) {
		var o = arguments[ 1 ] || {};
		var headers = { Accept: 'application/json' };
		headers[ cfg.header ] = cfg.nonce;
		if ( o.body ) {
			headers[ 'Content-Type' ] = 'application/json';
		}
		return fetch( cfg.api + path, {
			method: o.method || 'GET',
			credentials: 'same-origin',
			headers: headers,
			body: o.body ? JSON.stringify( o.body ) : undefined,
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( 'the site answered ' + r.status );
			}
			return r.json();
		} );
	}

	function say( text, isError ) {
		msg.textContent = text || '';
		msg.classList.toggle( 'is-error', !! isError );
	}

	function parseGmt( gmt ) {
		var d = new Date( String( gmt || '' ).replace( ' ', 'T' ) + 'Z' );
		return isNaN( d.getTime() ) ? null : d;
	}

	function when( gmt ) {
		var d = parseGmt( gmt );
		return d ? d.toLocaleString() : String( gmt || '' );
	}

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function dayString( d ) {
		return d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
	}

	function parseDay( s ) {
		var p = /^(\d{4})-(\d{2})-(\d{2})$/.exec( s || '' );
		return p ? new Date( Number( p[ 1 ] ), Number( p[ 2 ] ) - 1, Number( p[ 3 ] ) ) : null;
	}

	// A local time as the log's UTC form, "YYYY-MM-DD HH:MM:SS".
	function gmtOf( d ) {
		return d.toISOString().slice( 0, 19 ).replace( 'T', ' ' );
	}

	// A local day (YYYY-MM-DD), moved by `add` days, as the UTC time it starts.
	function utcStart( day, add ) {
		var d = parseDay( day );
		return d ? gmtOf( new Date( d.getFullYear(), d.getMonth(), d.getDate() + add ) ) : '';
	}

	function percent( c ) {
		if ( c === null || c === undefined || c === '' ) {
			return null;
		}
		var v = Number( c );
		return isNaN( v ) ? null : Math.round( v * 100 );
	}

	function meter( c, big ) {
		var p = percent( c );
		var w = el( 'span', 'sgd-meter' + ( big ? ' is-big' : '' ) );
		if ( p === null ) {
			w.appendChild( el( 'span', 'sgd-faint', 'none' ) );
			w.title = 'No verdict, so no confidence';
			return w;
		}
		var track = el( 'span', 'sgd-meter-track' );
		var fill = el( 'span', 'sgd-meter-fill' );
		fill.style.width = p + '%';
		track.appendChild( fill );
		w.appendChild( track );
		w.appendChild( el( 'span', 'sgd-meter-n', p + '%' ) );
		return w;
	}

	function chip( kind, value, labels ) {
		return el( 'span', 'sgd-chip is-' + kind + '-' + value, labels[ value ] || value );
	}

	function segmented( label, choices, current, onPick ) {
		var s = el( 'div', 'sgd-seg' );
		s.setAttribute( 'role', 'group' );
		s.setAttribute( 'aria-label', label );
		var buttons = [];
		choices.forEach( function ( c ) {
			var b = button( c[ 1 ], 'sgd-seg-b', function () {
				onPick( c[ 0 ] );
			} );
			b.setAttribute( 'data-value', String( c[ 0 ] ) );
			buttons.push( b );
			s.appendChild( b );
		} );
		s.sync = function ( value ) {
			buttons.forEach( function ( b ) {
				var on = b.getAttribute( 'data-value' ) === String( value );
				b.classList.toggle( 'is-on', on );
				b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			} );
		};
		s.sync( current );
		return s;
	}

	function entries( obj ) {
		return Object.keys( obj ).map( function ( k ) {
			return [ k, obj[ k ] ];
		} );
	}

	function stamp() {
		return dayString( new Date() );
	}

	// ---- the frame -------------------------------------------------------------------------------------------------
	root.textContent = '';
	root.classList.add( 'sgd' );

	var head = el( 'header', 'sgd-head' );
	var headText = el( 'div', 'sgd-head-text' );
	headText.appendChild( el( 'h1', 'sgd-title', 'Senua Guard' ) );
	headText.appendChild( el( 'p', 'sgd-lede', 'Every form post on this site that got past the form lock, kept on this site with its verdict. Posts without a valid token are refused before they land and are only counted.' ) );
	head.appendChild( headText );
	var headSide = el( 'div', 'sgd-head-side' );
	var updated = el( 'span', 'sgd-updated' );
	headSide.appendChild( updated );
	headSide.appendChild(
		button( 'Refresh', 'sgd-btn', function () {
			if ( tab === 'reports' ) {
				loadReport();
			} else {
				load();
			}
		} )
	);
	head.appendChild( headSide );
	root.appendChild( head );

	var tabs = el( 'div', 'sgd-tabs' );
	tabs.setAttribute( 'role', 'tablist' );
	var tabButtons = {};
	var views = {};
	[ [ 'submissions', 'Submissions' ], [ 'reports', 'Reports' ] ].forEach( function ( t ) {
		var b = button( t[ 1 ], 'sgd-tab', function () {
			showTab( t[ 0 ] );
		} );
		b.setAttribute( 'role', 'tab' );
		b.id = 'sgd-tab-' + t[ 0 ];
		b.setAttribute( 'aria-controls', 'sgd-view-' + t[ 0 ] );
		b.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'ArrowRight' || e.key === 'ArrowLeft' ) {
				var other = t[ 0 ] === 'submissions' ? 'reports' : 'submissions';
				showTab( other );
				tabButtons[ other ].focus();
			}
		} );
		tabButtons[ t[ 0 ] ] = b;
		tabs.appendChild( b );
		var v = el( 'div', 'sgd-view' );
		v.id = 'sgd-view-' + t[ 0 ];
		v.setAttribute( 'role', 'tabpanel' );
		v.setAttribute( 'aria-labelledby', b.id );
		views[ t[ 0 ] ] = v;
	} );
	root.appendChild( tabs );
	root.appendChild( views.submissions );
	root.appendChild( views.reports );

	var msg = el( 'p', 'sgd-msg' );
	msg.setAttribute( 'role', 'status' );
	root.appendChild( msg );

	var reportLoaded = false;
	function showTab( name ) {
		tab = name;
		Object.keys( views ).forEach( function ( k ) {
			var on = k === name;
			views[ k ].hidden = ! on;
			tabButtons[ k ].classList.toggle( 'is-on', on );
			tabButtons[ k ].setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tabButtons[ k ].tabIndex = on ? 0 : -1;
		} );
		save();
		say( '' );
		if ( name === 'reports' && ! reportLoaded ) {
			reportLoaded = true;
			loadReport();
		} else if ( name === 'reports' && lastReport ) {
			drawChart( lastReport.line );
		}
	}

	// =================================================================================================================
	// Submissions
	// =================================================================================================================
	var tiles = el( 'div', 'sgd-tiles' );
	views.submissions.appendChild( tiles );

	// The filters open on request: the page shows the data first. The heading still says how many filters are on.
	var filters = el( 'section', 'sgd-card sgd-filters' );
	filters.setAttribute( 'aria-label', 'Filters' );
	var fHead = el( 'div', 'sgd-card-head' );
	var fTitle = el( 'h2', 'sgd-h2' );
	var fToggle = button( 'Filters', 'sgd-disclose', function () {
		disclose( filters, fToggle, grid.hidden );
	} );
	fToggle.setAttribute( 'aria-controls', 'sgd-filters-grid' );
	fTitle.appendChild( fToggle );
	fHead.appendChild( fTitle );
	var activeNote = el( 'span', 'sgd-active' );
	fHead.appendChild( activeNote );
	var reset = button( 'Reset filters', 'sgd-btn sgd-btn-quiet', function () {
		state = Object.assign( {}, DEFAULTS, { per: state.per } );
		changed();
	} );
	fHead.appendChild( reset );
	filters.appendChild( fHead );
	var grid = el( 'div', 'sgd-filters-grid' );
	grid.id = 'sgd-filters-grid';
	filters.appendChild( grid );
	views.submissions.appendChild( filters );
	disclose( filters, fToggle, false );

	// Open or close a card's body (every element after its head), and say so to assistive technology.
	function disclose( card, toggle, open ) {
		Array.prototype.forEach.call( card.children, function ( c, i ) {
			if ( i > 0 ) {
				c.hidden = ! open;
			}
		} );
		card.classList.toggle( 'is-closed', ! open );
		toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	}

	function group( parent, label, cls ) {
		var g = el( 'div', 'sgd-group' + ( cls ? ' ' + cls : '' ) );
		g.appendChild( el( 'div', 'sgd-label', label ) );
		parent.appendChild( g );
		return g;
	}

	var controls = {};

	function dateInput( key, label, holder, onSet ) {
		var w = el( 'label', 'sgd-date' );
		w.appendChild( el( 'span', 'sgd-sub', label ) );
		var i = el( 'input', 'sgd-input' );
		i.type = 'date';
		i.addEventListener( 'change', function () {
			onSet( key, i.value );
		} );
		w.appendChild( i );
		holder[ key ] = i;
		return w;
	}

	// Received: a date range and its presets.
	var gDates = group( grid, 'Received', 'is-dates' );
	var dates = el( 'div', 'sgd-dates' );
	function setDate( key, value ) {
		state[ key ] = value;
		if ( state.from && state.to && state.from > state.to ) {
			state[ key === 'from' ? 'to' : 'from' ] = value;
		}
		changed();
	}
	dates.appendChild( dateInput( 'from', 'From', controls, setDate ) );
	dates.appendChild( dateInput( 'to', 'To', controls, setDate ) );
	gDates.appendChild( dates );
	var presets = el( 'div', 'sgd-presets' );
	[ [ 'Today', 0 ], [ '7 days', 6 ], [ '30 days', 29 ], [ 'All time', -1 ] ].forEach( function ( p ) {
		presets.appendChild(
			button( p[ 0 ], 'sgd-pill', function () {
				if ( p[ 1 ] < 0 ) {
					state.from = '';
					state.to = '';
				} else {
					var now = new Date();
					state.to = dayString( now );
					state.from = dayString( new Date( now.getFullYear(), now.getMonth(), now.getDate() - p[ 1 ] ) );
				}
				changed();
			} )
		);
	} );
	gDates.appendChild( presets );

	// Verdict and admin mark: one choice each.
	var gVerdict = group( grid, 'Verdict' );
	controls.verdict = segmented( 'Verdict', entries( VERDICT_CHOICES ), state.verdict, function ( v ) {
		state.verdict = v;
		changed();
	} );
	gVerdict.appendChild( controls.verdict );
	var gMark = group( grid, 'Admin mark' );
	controls.mark = segmented( 'Admin mark', entries( MARK_CHOICES ), state.mark, function ( v ) {
		state.mark = v;
		changed();
	} );
	gMark.appendChild( controls.mark );

	// Visitor address and form address: typed, so asked after a pause.
	var typing = null;
	function text( label, key, placeholder, hint ) {
		var g = group( grid, label );
		var i = el( 'input', 'sgd-input' );
		i.type = 'search';
		i.placeholder = placeholder;
		i.spellcheck = false;
		i.setAttribute( 'aria-label', label );
		i.addEventListener( 'input', function () {
			state[ key ] = i.value;
			clearTimeout( typing );
			typing = setTimeout( changed, 350 );
		} );
		g.appendChild( i );
		g.appendChild( el( 'div', 'sgd-hint', hint ) );
		controls[ key ] = i;
	}
	text( 'Visitor IP address', 'visitor', '203.0.113.7', 'The whole address, or its start ending in a dot or colon (203.0.113.).' );
	text( 'Form address', 'target', '/contact/ or wp-login', 'Any part of the address the form posted to.' );

	// Confidence: a range with two handles.
	var gConf = group( grid, 'Confidence', 'is-wide' );
	var confLabel = el( 'div', 'sgd-conf-label' );
	gConf.appendChild( confLabel );
	var range = el( 'div', 'sgd-range' );
	range.appendChild( el( 'div', 'sgd-range-track' ) );
	function handle( key, label ) {
		var i = el( 'input' );
		i.type = 'range';
		i.min = '0';
		i.max = '100';
		i.step = '1';
		i.setAttribute( 'aria-label', label );
		i.addEventListener( 'input', function () {
			var v = Number( i.value );
			if ( key === 'lo' ) {
				state.lo = Math.min( v, state.hi );
			} else {
				state.hi = Math.max( v, state.lo );
			}
			drawRange();
		} );
		i.addEventListener( 'change', changed );
		range.appendChild( i );
		controls[ key ] = i;
	}
	handle( 'lo', 'Lowest confidence' );
	handle( 'hi', 'Highest confidence' );
	gConf.appendChild( range );
	var scale = el( 'div', 'sgd-scale' );
	[ '0%', '25%', '50%', '75%', '100%' ].forEach( function ( s ) {
		scale.appendChild( el( 'span', null, s ) );
	} );
	gConf.appendChild( scale );
	gConf.appendChild( el( 'div', 'sgd-hint', 'Posts with no verdict have no confidence: narrowing the range leaves them out.' ) );

	function drawRange() {
		controls.lo.value = String( state.lo );
		controls.hi.value = String( state.hi );
		controls.lo.setAttribute( 'aria-valuetext', state.lo + '%' );
		controls.hi.setAttribute( 'aria-valuetext', state.hi + '%' );
		// The lower handle on top when both sit at the right end, so it can still be moved.
		controls.lo.style.zIndex = state.lo >= 98 ? '3' : '1';
		range.style.setProperty( '--sgd-lo', state.lo + '%' );
		range.style.setProperty( '--sgd-hi', state.hi + '%' );
		confLabel.textContent = state.lo === 0 && state.hi === 100 ? 'Any confidence' : state.lo + '% to ' + state.hi + '%';
	}

	function activeFilters() {
		var n = 0;
		[ state.verdict !== 'all', state.mark !== 'all', !! ( state.from || state.to ), !! state.visitor.trim(), !! state.target.trim(), state.lo > 0 || state.hi < 100 ].forEach( function ( on ) {
			n += on ? 1 : 0;
		} );
		return n;
	}

	function drawFilters() {
		controls.from.value = state.from;
		controls.to.value = state.to;
		controls.visitor.value = state.visitor;
		controls.target.value = state.target;
		controls.verdict.sync( state.verdict );
		controls.mark.sync( state.mark );
		drawRange();
		var n = activeFilters();
		activeNote.textContent = n ? n + ( n === 1 ? ' filter on' : ' filters on' ) : 'Showing everything';
		activeNote.classList.toggle( 'is-on', n > 0 );
		reset.disabled = n === 0;
	}

	function changed() {
		state.page = 1;
		drawFilters();
		save();
		load();
	}

	function query( page, per ) {
		var q = [ 'verdict=' + enc( state.verdict ), 'mark=' + enc( state.mark ), 'page=' + page, 'per=' + per ];
		var from = utcStart( state.from, 0 );
		var to = utcStart( state.to, 1 ); // the end of the "to" day, exclusive
		if ( from ) {
			q.push( 'from=' + enc( from ) );
		}
		if ( to ) {
			q.push( 'to=' + enc( to ) );
		}
		if ( state.visitor.trim() ) {
			q.push( 'visitor=' + enc( state.visitor.trim() ) );
		}
		if ( state.target.trim() ) {
			q.push( 'target=' + enc( state.target.trim() ) );
		}
		if ( state.lo > 0 || state.hi < 100 ) {
			q.push( 'conf_min=' + ( state.lo / 100 ).toFixed( 2 ), 'conf_max=' + ( state.hi / 100 ).toFixed( 2 ) );
		}
		return '?' + q.join( '&' );
	}

	var body = el( 'div', 'sgd-body' );
	var list = el( 'section', 'sgd-card sgd-list' );
	list.setAttribute( 'aria-label', 'Submissions' );
	var detail = el( 'aside', 'sgd-card sgd-detail' );
	detail.setAttribute( 'aria-label', 'The chosen submission' );
	body.appendChild( list );
	body.appendChild( detail );
	views.submissions.appendChild( body );

	function tile( label, value, cls, note ) {
		var t = el( 'div', 'sgd-tile ' + ( cls || '' ) );
		t.appendChild( el( 'div', 'sgd-tile-l', label ) );
		t.appendChild( el( 'div', 'sgd-tile-n', value ) );
		if ( note ) {
			t.appendChild( el( 'div', 'sgd-tile-note', note ) );
		}
		return t;
	}

	function drawTiles( counts ) {
		tiles.textContent = '';
		tiles.appendChild( tile( 'Refused before landing', num( cfg.counts && cfg.counts.refused ), 'is-refused', 'since the plugin was installed' ) );
		tiles.appendChild( tile( 'Allowed', num( counts.allow ), 'is-allow', 'judged normal by Guard' ) );
		tiles.appendChild( tile( 'Blocked', num( counts.block ), 'is-block', 'judged spam by Guard' ) );
		tiles.appendChild( tile( 'Held', num( counts.hold ), 'is-hold', 'kept in the site\'s own queue for your review' ) );
		tiles.appendChild( tile( 'Passed: no answer', num( counts.pass ), 'is-pass', 'went through unjudged' ) );
	}

	var COLUMNS = [ 'Received', 'Form', 'Visitor', 'Verdict', 'Confidence', 'Mark' ];

	function drawList( data ) {
		list.textContent = '';
		var bar = el( 'div', 'sgd-card-head' );
		bar.appendChild( el( 'h2', 'sgd-h2', num( data.total ) + ( data.total === 1 ? ' submission' : ' submissions' ) ) );
		var tools = el( 'div', 'sgd-tools' );
		var perWrap = el( 'label', 'sgd-per' );
		perWrap.appendChild( el( 'span', null, 'Rows' ) );
		var per = el( 'select', 'sgd-input' );
		[ 25, 50, 100 ].forEach( function ( n ) {
			var o = el( 'option', null, n );
			o.value = String( n );
			per.appendChild( o );
		} );
		per.value = String( state.per );
		per.addEventListener( 'change', function () {
			state.per = Number( per.value );
			changed();
		} );
		perWrap.appendChild( per );
		tools.appendChild( perWrap );
		var dl = button( 'Download .xlsx', 'sgd-btn', function () {
			exportList( data.total, dl );
		} );
		dl.disabled = ! data.total;
		tools.appendChild( dl );
		bar.appendChild( tools );
		list.appendChild( bar );

		var scroll = el( 'div', 'sgd-scroll' );
		var t = el( 'table', 'sgd-table' );
		var hr = el( 'tr' );
		COLUMNS.forEach( function ( h ) {
			var th = el( 'th', h === 'Confidence' ? 'is-conf' : null, h );
			th.scope = 'col';
			hr.appendChild( th );
		} );
		var thead = el( 'thead' );
		thead.appendChild( hr );
		t.appendChild( thead );
		var tb = el( 'tbody' );
		if ( ! data.rows.length ) {
			var er = el( 'tr' );
			var ec = el( 'td', 'sgd-empty' );
			ec.colSpan = COLUMNS.length;
			ec.appendChild( el( 'p', null, activeFilters() ? 'No submissions match these filters.' : 'No submissions yet. Posts that get past the form lock appear here.' ) );
			if ( activeFilters() ) {
				ec.appendChild(
					button( 'Reset filters', 'sgd-btn sgd-btn-quiet', function () {
						reset.click();
					} )
				);
			}
			er.appendChild( ec );
			tb.appendChild( er );
		}
		data.rows.forEach( function ( r ) {
			var tr = el( 'tr', String( r.id ) === String( selected ) ? 'is-selected' : '' );
			tr.tabIndex = 0;
			var d = parseGmt( r.created_gmt );
			var c1 = el( 'td', 'sgd-when' );
			c1.appendChild( el( 'span', 'sgd-day', d ? d.toLocaleDateString() : r.created_gmt ) );
			c1.appendChild( el( 'span', 'sgd-time', d ? d.toLocaleTimeString() : '' ) );
			tr.appendChild( c1 );
			var c2 = el( 'td', 'sgd-form' );
			c2.appendChild( el( 'span', 'sgd-surface', r.surface ) );
			var tg = el( 'span', 'sgd-target', r.target );
			tg.title = r.target;
			c2.appendChild( tg );
			tr.appendChild( c2 );
			tr.appendChild( el( 'td', 'sgd-ip', r.visitor || 'unknown' ) );
			var c4 = el( 'td' );
			c4.appendChild( chip( 'verdict', r.verdict, VERDICTS ) );
			tr.appendChild( c4 );
			var c5 = el( 'td', 'is-conf' );
			c5.appendChild( meter( r.confidence ) );
			tr.appendChild( c5 );
			var c6 = el( 'td' );
			if ( r.mark && r.mark !== 'none' ) {
				c6.appendChild( chip( 'mark', r.mark, { allowed: 'Allowed', spam: 'Spam' } ) );
			} else {
				c6.appendChild( el( 'span', 'sgd-faint', 'none' ) );
			}
			tr.appendChild( c6 );
			function open() {
				selected = r.id;
				Array.prototype.forEach.call( tb.children, function ( row ) {
					row.classList.remove( 'is-selected' );
				} );
				tr.classList.add( 'is-selected' );
				show( r.id );
			}
			tr.addEventListener( 'click', open );
			tr.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) {
					e.preventDefault();
					open();
				}
			} );
			tb.appendChild( tr );
		} );
		t.appendChild( tb );
		scroll.appendChild( t );
		list.appendChild( scroll );

		var pages = Math.max( 1, Math.ceil( data.total / state.per ) );
		var first = data.total ? ( state.page - 1 ) * state.per + 1 : 0;
		var last = Math.min( data.total, state.page * state.per );
		var nav = el( 'div', 'sgd-pages' );
		var prev = button( 'Newer', 'sgd-btn', function () {
			state.page -= 1;
			save();
			load();
		} );
		prev.disabled = state.page <= 1;
		var next = button( 'Older', 'sgd-btn', function () {
			state.page += 1;
			save();
			load();
		} );
		next.disabled = state.page >= pages;
		nav.appendChild( prev );
		nav.appendChild( el( 'span', 'sgd-faint', data.total ? first + ' to ' + last + ' of ' + num( data.total ) + ', page ' + state.page + ' of ' + pages : 'Nothing to show' ) );
		nav.appendChild( next );
		list.appendChild( nav );
	}

	// Every row the filters match, a page of 200 at a time, into a workbook.
	function exportList( total, b ) {
		var rows = [ [ 'ID', 'Received', 'Surface', 'Form address', 'Visitor IP', 'Verdict', 'Confidence', 'Admin mark' ] ];
		var pages = Math.max( 1, Math.ceil( total / 200 ) );
		var label = b.textContent;
		b.disabled = true;
		function step( p ) {
			if ( p > pages ) {
				window.SenuaGuardXlsx.save( window.SenuaGuardXlsx.workbook( [ { name: 'Submissions', rows: rows } ] ), 'senua-guard-submissions-' + stamp() + '.xlsx' );
				b.textContent = label;
				b.disabled = false;
				say( 'Downloaded ' + num( rows.length - 1 ) + ' submissions.' );
				return;
			}
			b.textContent = 'Preparing ' + Math.round( ( ( p - 1 ) / pages ) * 100 ) + '%';
			call( '/log' + query( p, 200 ) )
				.then( function ( data ) {
					( data.rows || [] ).forEach( function ( r ) {
						var c = percent( r.confidence );
						rows.push( [ Number( r.id ), when( r.created_gmt ), r.surface, r.target, r.visitor, VERDICTS[ r.verdict ] || r.verdict, c === null ? '' : c / 100, MARKS[ r.mark ] || r.mark ] );
					} );
					step( p + 1 );
				} )
				.catch( function ( e ) {
					b.textContent = label;
					b.disabled = false;
					say( 'Could not prepare the download: ' + e.message + '.', true );
				} );
		}
		if ( ! window.SenuaGuardXlsx ) {
			b.disabled = false;
			say( 'The download needs xlsx.js, which this page did not load.', true );
			return;
		}
		step( 1 );
	}

	function kv( dl, k, v ) {
		dl.appendChild( el( 'dt', null, k ) );
		dl.appendChild( el( 'dd', null, v ) );
	}

	// A submission's fields as rows: a nested field is shown by its path (names.first_name).
	function flatten( obj, prefix, out ) {
		Object.keys( obj ).forEach( function ( k ) {
			var v = obj[ k ];
			var name = prefix ? prefix + '.' + k : k;
			if ( v && typeof v === 'object' && Object.keys( v ).length ) {
				flatten( v, name, out );
			} else {
				out.push( [ name, v === null || v === undefined || typeof v === 'object' ? '' : String( v ) ] );
			}
		} );
		return out;
	}

	function drawDetail( r ) {
		detail.textContent = '';
		var top = el( 'div', 'sgd-card-head' );
		top.appendChild( el( 'h2', 'sgd-h2', 'Submission ' + r.id ) );
		top.appendChild(
			button( 'Close', 'sgd-btn sgd-btn-quiet', function () {
				selected = null;
				placeholder();
				load();
			} )
		);
		detail.appendChild( top );

		var verdict = el( 'div', 'sgd-verdict' );
		verdict.appendChild( chip( 'verdict', r.verdict, VERDICTS ) );
		if ( r.mark && r.mark !== 'none' ) {
			verdict.appendChild( chip( 'mark', r.mark, MARKS ) );
		}
		verdict.appendChild( meter( r.confidence, true ) );
		detail.appendChild( verdict );

		var dl = el( 'dl', 'sgd-kv' );
		kv( dl, 'Received', when( r.created_gmt ) );
		kv( dl, 'Form', r.surface + ', ' + r.target );
		kv( dl, 'Visitor', r.visitor || 'unknown' );
		kv( dl, 'Browser', r.user_agent || 'unknown' );
		kv( dl, 'Token to post', r.token_age_ms ? Math.round( r.token_age_ms / 1000 ) + ' s' : 'under a second' );
		kv( dl, 'Mode', r.mode );
		kv( dl, 'Admin mark', ( MARKS[ r.mark ] || r.mark ) + ( r.marked_gmt ? ', ' + when( r.marked_gmt ) : '' ) );
		detail.appendChild( dl );

		var same = el( 'div', 'sgd-presets' );
		function narrow( label, key, value ) {
			if ( value ) {
				same.appendChild(
					button( label, 'sgd-pill', function () {
						state[ key ] = value;
						changed();
					} )
				);
			}
		}
		narrow( 'All from this visitor', 'visitor', r.visitor );
		narrow( 'All to this form', 'target', String( r.target || '' ).split( '?' )[ 0 ] );
		detail.appendChild( same );

		detail.appendChild( el( 'h3', 'sgd-h3', 'Why' ) );
		var why = el( 'ul', 'sgd-why' );
		var reasons = r.reasons && typeof r.reasons === 'object' ? r.reasons : {};
		var keys = Object.keys( reasons );
		if ( ! keys.length ) {
			why.appendChild( el( 'li', null, 'Guard gave no reasons for this one.' ) );
		}
		keys.forEach( function ( k ) {
			var v = reasons[ k ];
			why.appendChild( el( 'li', null, REASONS[ v ] || REASONS[ k ] || k + ': ' + ( typeof v === 'string' ? v : JSON.stringify( v ) ) ) );
		} );
		detail.appendChild( why );

		detail.appendChild( el( 'h3', 'sgd-h3', 'What was posted' ) );
		var rows = flatten( r.fields && typeof r.fields === 'object' ? r.fields : {}, '', [] );
		if ( ! rows.length ) {
			detail.appendChild( el( 'p', 'sgd-faint', 'No fields.' ) );
		} else {
			var ft = el( 'table', 'sgd-fields' );
			rows.forEach( function ( f ) {
				var tr = el( 'tr' );
				tr.appendChild( el( 'th', null, f[ 0 ] ) );
				tr.appendChild( el( 'td', f[ 1 ] === '[not kept]' ? 'sgd-faint' : null, f[ 1 ] ) );
				ft.appendChild( tr );
			} );
			var fw = el( 'div', 'sgd-scroll' );
			fw.appendChild( ft );
			detail.appendChild( fw );
		}

		var acts = el( 'div', 'sgd-actions' );
		function act( label, mark, cls ) {
			var b = button( label, 'sgd-btn ' + cls, function () {
				b.disabled = true;
				call( '/log/' + r.id + '/mark', { method: 'POST', body: { mark: mark } } )
					.then( function ( updatedRow ) {
						say( mark === 'allowed' ? ( updatedRow && updatedRow.released === true ? 'Allowed. The held post is released.' : 'Marked as allowed.' ) : mark === 'spam' ? 'Marked as spam.' : 'Mark cleared.' );
						drawDetail( updatedRow );
						load();
					} )
					.catch( function ( e ) {
						say( 'Could not save the mark: ' + e.message + '.', true );
						b.disabled = false;
					} );
			} );
			b.disabled = r.mark === mark;
			acts.appendChild( b );
		}
		act( 'Allow', 'allowed', 'sgd-btn-good' );
		act( 'Mark as spam', 'spam', 'sgd-btn-bad' );
		act( 'Clear mark', 'none', 'sgd-btn-quiet' );
		detail.appendChild( acts );
	}

	// No submission chosen: the list takes the whole width, and the detail panel is closed.
	function placeholder() {
		detail.textContent = '';
		detail.hidden = true;
		body.classList.remove( 'has-detail' );
	}

	function show( id ) {
		detail.hidden = false;
		body.classList.add( 'has-detail' );
		detail.textContent = '';
		detail.appendChild( el( 'p', 'sgd-faint', 'Loading submission ' + id + '...' ) );
		call( '/log/' + id )
			.then( drawDetail )
			.catch( function ( e ) {
				detail.textContent = '';
				detail.appendChild( el( 'p', 'sgd-msg is-error', 'Could not load it: ' + e.message + '.' ) );
			} );
	}

	function load() {
		var mine = ++latest;
		list.classList.add( 'is-loading' );
		call( '/log' + query( state.page, state.per ) )
			.then( function ( data ) {
				if ( mine !== latest ) {
					return;
				}
				var total = Number( data.total ) || 0;
				var pages = Math.max( 1, Math.ceil( total / state.per ) );
				if ( state.page > pages ) {
					state.page = pages;
					save();
					load();
					return;
				}
				say( '' );
				drawTiles( data.counts || {} );
				drawList( { rows: Array.isArray( data.rows ) ? data.rows : [], total: total } );
				updated.textContent = 'Updated ' + new Date().toLocaleTimeString();
			} )
			.catch( function ( e ) {
				if ( mine === latest ) {
					say( 'Could not load the review log: ' + e.message + '.', true );
				}
			} )
			.then( function () {
				if ( mine === latest ) {
					list.classList.remove( 'is-loading' );
				}
			} );
	}

	// =================================================================================================================
	// Reports
	// =================================================================================================================
	// The graph first: the period and the downloads open on request, their heading naming the period shown.
	var rControls = el( 'section', 'sgd-card sgd-report-controls' );
	rControls.setAttribute( 'aria-label', 'Report period' );
	var rHead = el( 'div', 'sgd-card-head' );
	var rTitle = el( 'h2', 'sgd-h2' );
	var rToggle = button( 'Period and downloads', 'sgd-disclose', function () {
		disclose( rControls, rToggle, rGrid.hidden );
	} );
	rToggle.setAttribute( 'aria-controls', 'sgd-report-grid' );
	rTitle.appendChild( rToggle );
	rHead.appendChild( rTitle );
	var rNote = el( 'span', 'sgd-active' );
	rHead.appendChild( rNote );
	rControls.appendChild( rHead );
	var rGrid = el( 'div', 'sgd-filters-grid' );
	rGrid.id = 'sgd-report-grid';
	rControls.appendChild( rGrid );
	views.reports.appendChild( rControls );

	var gUnit = group( rGrid, 'Report' );
	var unitSeg = segmented( 'Report', [ [ 'day', 'Daily' ], [ 'week', 'Weekly' ], [ 'month', 'Monthly' ] ], report.unit, function ( u ) {
		report.unit = u;
		report.span = SPANS[ u ][ 1 ][ 0 ];
		report.from = '';
		report.to = '';
		reportChanged();
	} );
	gUnit.appendChild( unitSeg );
	var gSpan = group( rGrid, 'Over the last' );
	var spanHolder = el( 'div' );
	gSpan.appendChild( spanHolder );
	var gCustom = group( rGrid, 'Or between', 'is-dates' );
	var rDates = el( 'div', 'sgd-dates' );
	var rInputs = {};
	function setReportDate( key, value ) {
		report[ key ] = value;
		if ( report.from && report.to && report.from > report.to ) {
			report[ key === 'from' ? 'to' : 'from' ] = value;
		}
		reportChanged();
	}
	rDates.appendChild( dateInput( 'from', 'From', rInputs, setReportDate ) );
	rDates.appendChild( dateInput( 'to', 'To', rInputs, setReportDate ) );
	gCustom.appendChild( rDates );
	var gDown = group( rGrid, 'Download' );
	var downs = el( 'div', 'sgd-presets' );
	var dlX = button( 'Excel workbook (.xlsx)', 'sgd-btn sgd-btn-primary', function () {
		downloadReport( 'xlsx' );
	} );
	var dlC = button( 'Timeline (.csv)', 'sgd-btn', function () {
		downloadReport( 'csv' );
	} );
	downs.appendChild( dlX );
	downs.appendChild( dlC );
	gDown.appendChild( downs );
	gDown.appendChild( el( 'div', 'sgd-hint', 'The workbook holds every table below, one sheet each.' ) );
	disclose( rControls, rToggle, false );

	// The period in words, for the closed heading: "Daily, the last 30 days" or "Weekly, 3 Nov 2026 to 16 Nov 2026".
	function periodWords() {
		var unit = { day: 'Daily', week: 'Weekly', month: 'Monthly' }[ report.unit ];
		if ( report.from || report.to ) {
			var f = parseDay( report.from ) || parseDay( report.to );
			var t = parseDay( report.to ) || parseDay( report.from );
			var opts = { day: 'numeric', month: 'short', year: 'numeric' };
			return unit + ', ' + f.toLocaleDateString( undefined, opts ) + ' to ' + t.toLocaleDateString( undefined, opts );
		}
		var span = '';
		SPANS[ report.unit ].forEach( function ( s ) {
			if ( s[ 0 ] === report.span ) {
				span = s[ 1 ];
			}
		} );
		return unit + ', the last ' + ( span || report.span );
	}

	function drawReportControls() {
		rNote.textContent = periodWords();
		unitSeg.sync( report.unit );
		spanHolder.textContent = '';
		var custom = !! ( report.from || report.to );
		var seg = segmented( 'Over the last', SPANS[ report.unit ], custom ? '' : report.span, function ( n ) {
			report.span = n;
			report.from = '';
			report.to = '';
			reportChanged();
		} );
		spanHolder.appendChild( seg );
		rInputs.from.value = report.from;
		rInputs.to.value = report.to;
	}

	function reportChanged() {
		drawReportControls();
		save();
		loadReport();
	}

	// The first day of the period (day, week from Monday, month) that holds the local day d.
	function periodStart( unit, d ) {
		if ( unit === 'week' ) {
			return new Date( d.getFullYear(), d.getMonth(), d.getDate() - ( ( d.getDay() + 6 ) % 7 ) );
		}
		if ( unit === 'month' ) {
			return new Date( d.getFullYear(), d.getMonth(), 1 );
		}
		return new Date( d.getFullYear(), d.getMonth(), d.getDate() );
	}

	function periodNext( unit, d, k ) {
		if ( unit === 'week' ) {
			return new Date( d.getFullYear(), d.getMonth(), d.getDate() + 7 * k );
		}
		if ( unit === 'month' ) {
			return new Date( d.getFullYear(), d.getMonth() + k, 1 );
		}
		return new Date( d.getFullYear(), d.getMonth(), d.getDate() + k );
	}

	// The report's range as local times: [start, end), whole periods.
	function reportRange() {
		var u = report.unit;
		if ( report.from || report.to ) {
			var f = parseDay( report.from ) || parseDay( report.to );
			var t = parseDay( report.to ) || parseDay( report.from );
			return [ periodStart( u, f ), periodNext( u, periodStart( u, t ), 1 ) ];
		}
		var now = periodStart( u, new Date() );
		return [ periodNext( u, now, 1 - report.span ), periodNext( u, now, 1 ) ];
	}

	function periodLabel( unit, d ) {
		if ( unit === 'month' ) {
			return d.toLocaleDateString( undefined, { month: 'short', year: 'numeric' } );
		}
		if ( unit === 'week' ) {
			return 'Week of ' + d.toLocaleDateString( undefined, { day: 'numeric', month: 'short' } );
		}
		return d.toLocaleDateString( undefined, { weekday: 'short', day: 'numeric', month: 'short' } );
	}

	function shortLabel( unit, d ) {
		if ( unit === 'month' ) {
			return d.toLocaleDateString( undefined, { month: 'short' } ) + ( d.getMonth() === 0 ? ' ' + d.getFullYear() : '' );
		}
		return d.toLocaleDateString( undefined, { day: 'numeric', month: 'short' } );
	}

	// Every period in the range, with the server's counts where it had any, and the three series.
	function timeline( data, range ) {
		var byStart = {};
		( data.periods || [] ).forEach( function ( p ) {
			byStart[ p.start ] = p;
		} );
		var out = [];
		for ( var d = range[ 0 ]; d < range[ 1 ]; d = periodNext( report.unit, d, 1 ) ) {
			var p = byStart[ dayString( d ) ] || {};
			var allow = Number( p.allow || 0 );
			var block = Number( p.block || 0 );
			var pass = Number( p.pass || 0 );
			var pending = Number( p.pending || 0 );
			var hold = Number( p.hold || 0 );
			var refused = Number( p.refused || 0 );
			out.push( {
				date: d,
				allow: allow,
				block: block,
				pass: pass,
				pending: pending,
				hold: hold,
				refused: refused,
				total: allow + block + pass + pending + hold + refused,
				allowed: allow + pass + pending,
				blocked: block + refused,
			} );
		}
		return out;
	}

	var chartCard = el( 'section', 'sgd-card sgd-chart-card' );
	chartCard.setAttribute( 'aria-label', 'Submissions over time' );
	views.reports.appendChild( chartCard );
	var metrics = el( 'div', 'sgd-tiles' );
	views.reports.appendChild( metrics );
	var tables = el( 'div', 'sgd-report-grid' );
	views.reports.appendChild( tables );

	function drawMetrics( line, data ) {
		var sum = { total: 0, allowed: 0, blocked: 0, refused: 0, block: 0, allow: 0, pass: 0, pending: 0, hold: 0 };
		line.forEach( function ( p ) {
			Object.keys( sum ).forEach( function ( k ) {
				sum[ k ] += p[ k ];
			} );
		} );
		var spam = 0;
		( data.marks || [] ).forEach( function ( m ) {
			if ( m.name === 'spam' ) {
				spam = m.n;
			}
		} );
		metrics.textContent = '';
		metrics.appendChild( tile( 'Total submissions', num( sum.total ), 'is-total', 'every post in the period' ) );
		metrics.appendChild( tile( 'Blocked', num( sum.blocked ), 'is-block', num( sum.refused ) + ' refused before landing, ' + num( sum.block ) + ' judged spam' ) );
		metrics.appendChild( tile( 'Held', num( sum.hold ), 'is-hold', 'kept in the site\'s own queue for your review' ) );
		metrics.appendChild( tile( 'Allowed', num( sum.allow ), 'is-allow', 'judged normal by Guard' ) );
		metrics.appendChild( tile( 'Passed', num( sum.pass ), 'is-pass', 'went through unjudged' ) );
		metrics.appendChild( tile( 'Waiting', num( sum.pending ), 'is-pending', 'Guard has not answered yet' ) );
		metrics.appendChild( tile( 'Block rate', sum.total ? Math.round( ( sum.blocked / sum.total ) * 1000 ) / 10 + '%' : 'none', 'is-rate', 'of every post' ) );
		metrics.appendChild( tile( 'Marked spam by an admin', num( spam ), 'is-pass', 'of the posts that landed' ) );
		return sum;
	}

	// A round step for an axis from 0 to max with about `n` ticks.
	function niceStep( max, n ) {
		var raw = Math.max( 1, max ) / n;
		var pow = Math.pow( 10, Math.floor( Math.log( raw ) / Math.LN10 ) );
		var f = raw / pow;
		return Math.max( 1, ( f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10 ) * pow );
	}

	var hidden = {};
	report.hidden.split( ',' ).forEach( function ( k ) {
		if ( k ) {
			hidden[ k ] = true;
		}
	} );

	function drawChart( line ) {
		drawnWidth = chartCard.clientWidth;
		chartCard.textContent = '';
		var headRow = el( 'div', 'sgd-card-head' );
		headRow.appendChild( el( 'h2', 'sgd-h2', 'Submissions over time' ) );
		var legend = el( 'div', 'sgd-legend' );
		SERIES.forEach( function ( s ) {
			var b = button( s.label, 'sgd-key is-' + s.key, function () {
				hidden[ s.key ] = ! hidden[ s.key ];
				report.hidden = Object.keys( hidden ).filter( function ( k ) {
					return hidden[ k ];
				} ).join( ',' );
				save();
				drawChart( line );
			} );
			b.setAttribute( 'aria-pressed', hidden[ s.key ] ? 'false' : 'true' );
			b.classList.toggle( 'is-off', !! hidden[ s.key ] );
			b.insertBefore( el( 'span', 'sgd-swatch' ), b.firstChild );
			legend.appendChild( b );
		} );
		headRow.appendChild( legend );
		chartCard.appendChild( headRow );

		// Drawn at the card's own width, so the axis text is the size the stylesheet gives it.
		var W = chartCard.clientWidth ? Math.max( 320, chartCard.clientWidth - 34 ) : 960;
		var H = W < 600 ? 240 : 300;
		var L = 48;
		var R = 16;
		var T = 14;
		var B = 36;
		var pw = W - L - R;
		var ph = H - T - B;
		var n = line.length;
		var shown = SERIES.filter( function ( s ) {
			return ! hidden[ s.key ];
		} );
		var max = 0;
		line.forEach( function ( p ) {
			shown.forEach( function ( s ) {
				max = Math.max( max, p[ s.key ] );
			} );
		} );
		var step = niceStep( max, 4 );
		var top = Math.max( step, Math.ceil( max / step ) * step );
		function x( i ) {
			return n <= 1 ? L + pw / 2 : L + ( i * pw ) / ( n - 1 );
		}
		function y( v ) {
			return T + ph - ( v / top ) * ph;
		}

		var wrap = el( 'div', 'sgd-chart' );
		var s = svg( 'svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': 'Submissions over time: blocked, held, allowed, passed and waiting for each period. The table below holds the same numbers.' } );
		for ( var v = 0; v <= top; v += step ) {
			s.appendChild( svg( 'line', { x1: L, x2: W - R, y1: y( v ), y2: y( v ), class: v === 0 ? 'sgd-axis' : 'sgd-grid' } ) );
			s.appendChild( svg( 'text', { x: L - 8, y: y( v ) + 4, class: 'sgd-tick', 'text-anchor': 'end' }, v.toLocaleString() ) );
		}
		var every = Math.max( 1, Math.ceil( n / Math.max( 3, Math.floor( pw / 90 ) ) ) );
		line.forEach( function ( p, i ) {
			if ( i % every === 0 ) {
				s.appendChild( svg( 'text', { x: x( i ), y: H - B + 20, class: 'sgd-tick', 'text-anchor': 'middle' }, shortLabel( report.unit, p.date ) ) );
			}
		} );
		shown.forEach( function ( sr ) {
			var d = '';
			line.forEach( function ( p, i ) {
				d += ( i ? ' L' : 'M' ) + x( i ) + ' ' + y( p[ sr.key ] );
			} );
			s.appendChild( svg( 'path', { d: d, class: 'sgd-line is-' + sr.key } ) );
			if ( n <= 45 ) {
				line.forEach( function ( p, i ) {
					s.appendChild( svg( 'circle', { cx: x( i ), cy: y( p[ sr.key ] ), r: 3, class: 'sgd-dot is-' + sr.key } ) );
				} );
			}
		} );
		var guide = svg( 'line', { x1: 0, x2: 0, y1: T, y2: T + ph, class: 'sgd-guide' } );
		guide.style.display = 'none';
		s.appendChild( guide );
		wrap.appendChild( s );
		var tip = el( 'div', 'sgd-tip' );
		tip.hidden = true;
		wrap.appendChild( tip );
		function point( clientX ) {
			var box = s.getBoundingClientRect();
			var px = ( ( clientX - box.left ) / box.width ) * W;
			var i = n <= 1 ? 0 : Math.round( ( ( px - L ) / pw ) * ( n - 1 ) );
			return Math.max( 0, Math.min( n - 1, i ) );
		}
		s.addEventListener( 'mousemove', function ( e ) {
			if ( ! n ) {
				return;
			}
			var i = point( e.clientX );
			var p = line[ i ];
			guide.setAttribute( 'x1', x( i ) );
			guide.setAttribute( 'x2', x( i ) );
			guide.style.display = '';
			tip.textContent = '';
			tip.appendChild( el( 'div', 'sgd-tip-h', periodLabel( report.unit, p.date ) + ': ' + num( p.total ) + ' in all' ) );
			SERIES.forEach( function ( sr ) {
				var row = el( 'div', 'sgd-tip-r is-' + sr.key );
				row.appendChild( el( 'span', 'sgd-swatch' ) );
				row.appendChild( el( 'span', null, sr.label ) );
				row.appendChild( el( 'b', null, num( p[ sr.key ] ) ) );
				tip.appendChild( row );
			} );
			if ( p.refused ) {
				tip.appendChild( el( 'div', 'sgd-tip-n', num( p.refused ) + ' refused before landing' ) );
			}
			tip.hidden = false;
			var box = s.getBoundingClientRect();
			var left = ( x( i ) / W ) * box.width;
			tip.style.left = Math.min( Math.max( 0, left + 12 ), Math.max( 0, box.width - tip.offsetWidth ) ) + 'px';
		} );
		s.addEventListener( 'mouseleave', function () {
			guide.style.display = 'none';
			tip.hidden = true;
		} );
		chartCard.appendChild( wrap );

		var details = el( 'details', 'sgd-as-table' );
		details.appendChild( el( 'summary', null, 'Show the numbers as a table' ) );
		var scroll = el( 'div', 'sgd-scroll' );
		scroll.appendChild(
			table(
				[ 'Period', 'Total', 'Blocked', 'Refused before landing', 'Judged spam', 'Held for moderation', 'Allowed', 'Passed: no answer', 'Waiting' ],
				line.map( function ( p ) {
					return [ periodLabel( report.unit, p.date ), num( p.total ), num( p.blocked ), num( p.refused ), num( p.block ), num( p.hold ), num( p.allow ), num( p.pass ), num( p.pending ) ];
				} ),
				'sgd-table is-numbers'
			)
		);
		details.appendChild( scroll );
		chartCard.appendChild( details );
	}

	function table( headers, rows, cls ) {
		var t = el( 'table', cls || 'sgd-table is-numbers' );
		var hr = el( 'tr' );
		headers.forEach( function ( h ) {
			var th = el( 'th', null, h );
			th.scope = 'col';
			hr.appendChild( th );
		} );
		var thead = el( 'thead' );
		thead.appendChild( hr );
		t.appendChild( thead );
		var tb = el( 'tbody' );
		rows.forEach( function ( r ) {
			var tr = el( 'tr' );
			r.forEach( function ( c ) {
				if ( c && c.nodeType ) {
					var td = el( 'td' );
					td.appendChild( c );
					tr.appendChild( td );
				} else {
					tr.appendChild( el( 'td', null, c ) );
				}
			} );
			tb.appendChild( tr );
		} );
		t.appendChild( tb );
		return t;
	}

	// A name with a bar for its share of the largest count in its list.
	function barCell( name, n, max, onClick ) {
		var w = el( 'div', 'sgd-barcell' );
		var label = onClick ? button( name, 'sgd-link', onClick ) : el( 'span', 'sgd-barname', name );
		label.title = name;
		w.appendChild( label );
		var track = el( 'span', 'sgd-bar' );
		var fill = el( 'span', 'sgd-bar-fill' );
		fill.style.width = ( max ? Math.max( 2, Math.round( ( n / max ) * 100 ) ) : 0 ) + '%';
		track.appendChild( fill );
		w.appendChild( track );
		return w;
	}

	function listCard( title, note, headers, rows ) {
		var c = el( 'section', 'sgd-card' );
		c.setAttribute( 'aria-label', title );
		var h = el( 'div', 'sgd-card-head' );
		h.appendChild( el( 'h2', 'sgd-h2', title ) );
		c.appendChild( h );
		if ( ! rows.length ) {
			c.appendChild( el( 'p', 'sgd-faint', 'Nothing in this period.' ) );
		} else {
			var scroll = el( 'div', 'sgd-scroll' );
			scroll.appendChild( table( headers, rows ) );
			c.appendChild( scroll );
		}
		if ( note ) {
			c.appendChild( el( 'p', 'sgd-hint', note ) );
		}
		tables.appendChild( c );
	}

	function goSubmissions( key, value ) {
		state = Object.assign( {}, DEFAULTS, { per: state.per } );
		state[ key ] = value;
		showTab( 'submissions' );
		changed();
	}

	function drawTables( data ) {
		tables.textContent = '';
		var vmax = ( data.visitors || [] ).reduce( function ( m, r ) {
			return Math.max( m, r.n );
		}, 0 );
		listCard(
			'Visitor IP addresses',
			'Posts that landed, by the address they came from. Refused posts keep no address.',
			[ 'Address', 'Posts', 'Judged spam', 'Marked spam' ],
			( data.visitors || [] ).map( function ( r ) {
				return [
					barCell( r.name || 'unknown', r.n, vmax, r.name ? function () {
						goSubmissions( 'visitor', r.name );
					} : null ),
					num( r.n ),
					num( r.blocked ),
					num( r.spam ),
				];
			} )
		);
		var tmax = ( data.targets || [] ).reduce( function ( m, r ) {
			return Math.max( m, r.n );
		}, 0 );
		listCard(
			'Form addresses',
			'Where the posts that landed were sent.',
			[ 'Address', 'Posts', 'Judged spam', 'Marked spam' ],
			( data.targets || [] ).map( function ( r ) {
				return [
					barCell( r.name, r.n, tmax, function () {
						goSubmissions( 'target', String( r.name ).split( '?' )[ 0 ] );
					} ),
					num( r.n ),
					num( r.blocked ),
					num( r.spam ),
				];
			} )
		);
		var smax = ( data.surfaces || [] ).reduce( function ( m, r ) {
			return Math.max( m, r.landed + r.refused );
		}, 0 );
		listCard(
			'Surfaces',
			'Comments, log-ins, form plugins, REST writes and other forms.',
			[ 'Surface', 'Landed', 'Refused', 'Total' ],
			( data.surfaces || [] )
				.slice()
				.sort( function ( a, b ) {
					return b.landed + b.refused - ( a.landed + a.refused );
				} )
				.map( function ( r ) {
					return [ barCell( r.name, r.landed + r.refused, smax ), num( r.landed ), num( r.refused ), num( r.landed + r.refused ) ];
				} )
		);
		var rmax = ( data.reasons || [] ).reduce( function ( m, r ) {
			return Math.max( m, r.n );
		}, 0 );
		listCard(
			'Why posts were refused',
			'Each refused post was stopped before ' + ( cfg.platform || 'the site' ) + ' or the form saw it.',
			[ 'Reason', 'Posts' ],
			( data.reasons || [] ).map( function ( r ) {
				return [ barCell( REFUSALS[ r.name ] || r.name, r.n, rmax ), num( r.n ) ];
			} )
		);
		// The client's own running counts: every refusal since the plugin was installed.
		var c = data.counts || cfg.counts || {};
		cfg.counts = c;
		var since = [ [ 'Refused before landing', c.refused ] ].concat(
			Object.keys( REFUSALS ).map( function ( k ) {
				return [ REFUSALS[ k ], c[ 'refused_' + k ] ];
			} )
		);
		if ( Number( c.moved ) > 0 ) {
			since.push( [ MOVED, c.moved ] );
		}
		listCard(
			'Since installed',
			'Running counts kept by the site, not limited to the period above or by the review log’s retention.',
			[ 'Count', 'Posts' ],
			since.map( function ( r ) {
				return [ r[ 0 ], num( r[ 1 ] ) ];
			} )
		);
	}

	function reportQuery( range ) {
		return '?unit=' + report.unit + '&from=' + enc( gmtOf( range[ 0 ] ) ) + '&to=' + enc( gmtOf( range[ 1 ] ) ) + '&offset=' + -new Date().getTimezoneOffset() + '&top=10';
	}

	function loadReport() {
		var mine = ++latestReport;
		var range = reportRange();
		views.reports.classList.add( 'is-loading' );
		call( '/report' + reportQuery( range ) )
			.then( function ( data ) {
				if ( mine !== latestReport ) {
					return;
				}
				var line = timeline( data, range );
				lastReport = { data: data, line: line, range: range, unit: report.unit };
				say( '' );
				drawMetrics( line, data );
				drawChart( line );
				drawTables( data );
				updated.textContent = 'Updated ' + new Date().toLocaleTimeString();
			} )
			.catch( function ( e ) {
				if ( mine === latestReport ) {
					say( 'Could not load the report: ' + e.message + '.', true );
				}
			} )
			.then( function () {
				if ( mine === latestReport ) {
					views.reports.classList.remove( 'is-loading' );
				}
			} );
	}

	function downloadReport( kind ) {
		if ( ! lastReport ) {
			return;
		}
		if ( ! window.SenuaGuardXlsx ) {
			say( 'The download needs xlsx.js, which this page did not load.', true );
			return;
		}
		var r = lastReport;
		var names = { day: 'daily', week: 'weekly', month: 'monthly' };
		var last = new Date( r.range[ 1 ].getFullYear(), r.range[ 1 ].getMonth(), r.range[ 1 ].getDate() - 1 );
		var base = 'senua-guard-report-' + names[ r.unit ] + '-' + dayString( r.range[ 0 ] ) + '-to-' + dayString( last );
		var timelineRows = [ [ 'Period starting', 'Total submissions', 'Allowed', 'Blocked', 'Refused before landing', 'Judged spam', 'Held for moderation', 'Passed: no answer', 'Allowed by Guard', 'Waiting for Guard' ] ].concat(
			r.line.map( function ( p ) {
				return [ dayString( p.date ), p.total, p.allowed, p.blocked, p.refused, p.block, p.hold, p.pass, p.allow, p.pending ];
			} )
		);
		if ( kind === 'csv' ) {
			window.SenuaGuardXlsx.save( window.SenuaGuardXlsx.csv( timelineRows ), base + '.csv' );
			return;
		}
		var sum = { total: 0, allowed: 0, blocked: 0, refused: 0, block: 0, hold: 0 };
		r.line.forEach( function ( p ) {
			Object.keys( sum ).forEach( function ( k ) {
				sum[ k ] += p[ k ];
			} );
		} );
		var site = cfg.platform ? cfg.platform + ' site ' + location.host : location.host;
		window.SenuaGuardXlsx.save(
			window.SenuaGuardXlsx.workbook( [
				{
					name: 'Summary',
					rows: [
						[ 'Senua Guard report', site ],
						[ 'Periods', names[ r.unit ] ],
						[ 'From', dayString( r.range[ 0 ] ) ],
						[ 'To', dayString( last ) ],
						[ 'Total submissions', sum.total ],
						[ 'Allowed', sum.allowed ],
						[ 'Blocked', sum.blocked ],
						[ 'Refused before landing', sum.refused ],
						[ 'Judged spam', sum.block ],
						[ 'Held for moderation', sum.hold ],
						[ 'Block rate', sum.total ? sum.blocked / sum.total : 0 ],
						[ 'Made', new Date().toLocaleString() ],
					],
				},
				{ name: 'Timeline', rows: timelineRows },
				{
					name: 'Visitor IPs',
					rows: [ [ 'Address', 'Posts', 'Judged spam', 'Marked spam' ] ].concat(
						( r.data.visitors || [] ).map( function ( v ) {
							return [ v.name, v.n, v.blocked, v.spam ];
						} )
					),
				},
				{
					name: 'Form addresses',
					rows: [ [ 'Address', 'Posts', 'Judged spam', 'Marked spam' ] ].concat(
						( r.data.targets || [] ).map( function ( v ) {
							return [ v.name, v.n, v.blocked, v.spam ];
						} )
					),
				},
				{
					name: 'Surfaces',
					rows: [ [ 'Surface', 'Landed', 'Refused', 'Total' ] ].concat(
						( r.data.surfaces || [] ).map( function ( v ) {
							return [ v.name, v.landed, v.refused, v.landed + v.refused ];
						} )
					),
				},
				{
					name: 'Refusal reasons',
					rows: [ [ 'Reason', 'Posts' ] ].concat(
						( r.data.reasons || [] ).map( function ( v ) {
							return [ REFUSALS[ v.name ] || v.name, v.n ];
						} )
					),
				},
			] ),
			base + '.xlsx'
		);
	}

	// The chart follows its card's width (the window, or the platform's admin menu folding away).
	var resizing = null;
	var drawnWidth = 0;
	function redraw() {
		clearTimeout( resizing );
		resizing = setTimeout( function () {
			if ( tab === 'reports' && lastReport && chartCard.clientWidth && chartCard.clientWidth !== drawnWidth ) {
				drawnWidth = chartCard.clientWidth;
				drawChart( lastReport.line );
			}
		}, 150 );
	}
	if ( window.ResizeObserver ) {
		new ResizeObserver( redraw ).observe( chartCard );
	} else {
		window.addEventListener( 'resize', redraw );
	}

	// ---- start -----------------------------------------------------------------------------------------------------
	drawFilters();
	drawReportControls();
	placeholder();
	showTab( tab );
	load();
})();
