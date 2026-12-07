/**
 * Product customiser wizard: glassware, design, details, review.
 *
 * Sends the finished design to the REST endpoints (see Rest_Controller), which store it and add it
 * to the cart. With a `revise` config it only collects new artwork for an existing order.
 */
( function () {
	'use strict';

	function el( tag, attributes, children ) {
		var node = document.createElement( tag );
		Object.keys( attributes || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attributes[ key ];
			} else if ( 'class' === key ) {
				node.className = attributes[ key ];
			} else {
				node.setAttribute( key, attributes[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			node.appendChild( child );
		} );
		return node;
	}

	function fill( template ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		return template.replace( /%(\d\$)?s/g, function ( match, position ) {
			return position ? values[ parseInt( position, 10 ) - 1 ] : values[ 0 ];
		} );
	}

	function money( amount ) {
		return '$' + amount.toLocaleString( 'en-AU', { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}

	function init( root ) {
		var config = JSON.parse( root.dataset.config );
		var text = config.text;
		var $ = function ( selector ) {
			return root.querySelector( selector );
		};

		var state = {
			step: 0,
			quantities: {},
			preview: { glass: config.glasses[ 0 ], colour: Object.keys( config.glasses[ 0 ].colours )[ 0 ] },
			mode: 'upload',
			upload: null,
			fileName: '',
			message: '',
			textMask: null,
			font: config.fonts[ 0 ],
			ink: config.colours[ 0 ],
			scale: 1,
			doubleSided: false
		};
		var cards = {};
		var revise = config.revise;
		var busy = false;
		var appliers = {};
		var focusers = {};
		// True when opened from a range page (?glass=&colour=&qty=): the wizard starts on the design step with that glass in the order,
		// and otherwise behaves as normal (Back goes to the glassware step).
		var prefilled = false;

		var images = {};
		var canvas = $( '.rc-custom__canvas' );
		var nextButton = $( '.rc-custom__next' );
		var backButton = $( '.rc-custom__back' );
		var blanksLink = $( '.rc-custom__blanks' );
		var doubleCostLabel = $( '.rc-custom__double-cost' );
		var notice = $( '.rc-custom__message' );
		var approve = $( '.rc-custom__approve' );
		var dateField = $( '#rc-custom-date' );
		var prices = $( '.rc-custom__prices' );
		var textRun = 0;
		var fileRun = 0;

		/* ---------- Order maths ---------- */

		function typeQuantity( glass ) {
			var chosen = state.quantities[ glass.key ];
			return chosen ? Object.keys( chosen ).reduce( function ( sum, colour ) {
				return sum + chosen[ colour ];
			}, 0 ) : 0;
		}

		function selectedGlasses() {
			return config.glasses.filter( function ( glass ) {
				return state.quantities[ glass.key ];
			} );
		}

		// The tier is set by everything ordered of one glass type, whatever its colour.
		function tierPrice( tiers, quantity ) {
			var price = tiers.length ? tiers[ 0 ][ 1 ] : 0;
			tiers.forEach( function ( tier ) {
				if ( quantity >= tier[ 0 ] ) {
					price = tier[ 1 ];
				}
			} );
			return price;
		}

		function unitPrice( glass, colour, quantity ) {
			return tierPrice( glass.colours[ colour ].tiers, quantity );
		}

		// What the printing costs on one glass: the printed price less the blank price. Null where the print fee applies instead.
		function printCost( glass, colour, quantity ) {
			var data = glass.colours[ colour ];

			return data.printed ? Math.max( 0, unitPrice( glass, colour, quantity ) - tierPrice( data.blank, quantity ) ) : null;
		}

		function order() {
			var lines = [];
			var units = 0;
			var feeUnits = 0;
			var goods = 0;
			var needsQuote = false;

			selectedGlasses().forEach( function ( glass ) {
				var quantity = typeQuantity( glass );
				needsQuote = needsQuote || quantity > glass.quote_above;
				Object.keys( state.quantities[ glass.key ] ).forEach( function ( colour ) {
					var count = state.quantities[ glass.key ][ colour ];
					if ( ! count ) {
						return;
					}
					var price = unitPrice( glass, colour, quantity );
					// A printed price list already includes the printing; only the others carry the print fee.
					var printed = !! glass.colours[ colour ].printed;
					lines.push( { glass: glass, colour: colour, count: count, price: price, amount: count * price, printed: printed } );
					units += count;
					feeUnits += printed ? 0 : count;
					goods += count * price;
				} );
			} );

			var fee = feeUnits ? config.printFee * ( config.feePerUnit ? feeUnits : 1 ) : 0;

			// Printing on both sides: the print cost of each line times the multiplier, less the side already priced in.
			// Worked out whether or not the switch is on, so the switch can show what it would add.
			var doubleCost = 0;
			var multiplier = Math.max( 1, config.doubleMultiplier );
			var feeDouble = 0;

			lines.forEach( function ( line ) {
				var cost = printCost( line.glass, line.colour, typeQuantity( line.glass ) );

				if ( null === cost ) {
					feeDouble += line.count;
				} else {
					doubleCost += line.count * cost * ( multiplier - 1 );
				}
			} );
			if ( feeDouble ) {
				doubleCost += config.printFee * ( multiplier - 1 ) * ( config.feePerUnit ? feeDouble : 1 );
			}
			doubleCost = Math.round( doubleCost * 100 ) / 100;

			var extra = state.doubleSided ? doubleCost : 0;

			return { lines: lines, units: units, feeUnits: feeUnits, fee: fee, extra: extra, doubleCost: doubleCost, total: goods + fee + extra, needsQuote: needsQuote };
		}

		/* ---------- Validation ---------- */

		function activeMask() {
			if ( 'upload' === state.mode ) {
				return state.upload;
			}
			return state.textMask;
		}

		function whiteOnWhite() {
			return '#FFFFFF' === state.ink.hex.toUpperCase() && order().lines.some( function ( line ) {
				return 'white' === line.colour;
			} );
		}

		function problem( step ) {
			if ( 0 === step ) {
				if ( ! selectedGlasses().length ) {
					return text.needGlass;
				}
				return selectedGlasses().some( function ( glass ) {
					return typeQuantity( glass ) < glass.min;
				} ) ? text.needMinimum : '';
			}
			if ( 1 === step ) {
				if ( ! activeMask() ) {
					return text.needDesign;
				}
				return whiteOnWhite() ? text.whiteOnWhite : '';
			}
			if ( 2 === step ) {
				if ( ! dateField.value ) {
					return text.needDate;
				}
				if ( dateField.value < earliest() ) {
					return fill( text.tooSoon, config.minLeadDays );
				}
			}
			return '';
		}

		function firstProblemBefore( step ) {
			for ( var i = 0; i < step; i++ ) {
				if ( problem( i ) ) {
					return i;
				}
			}
			return -1;
		}

		/* ---------- Preview ---------- */

		function image( url ) {
			if ( ! images[ url ] ) {
				images[ url ] = new Image();
				images[ url ].onload = renderPreviews;
				images[ url ].src = url;
			}
			return images[ url ];
		}

		function tint( mask ) {
			var out = document.createElement( 'canvas' );
			out.width = mask.width;
			out.height = mask.height;
			var context = out.getContext( '2d' );
			context.drawImage( mask, 0, 0 );
			context.globalCompositeOperation = 'source-in';
			context.fillStyle = state.ink.hex;
			context.fillRect( 0, 0, out.width, out.height );
			return out;
		}

		// Draws one glass with the design wrapped slightly around it.
		function paint( target, glass, colour ) {
			var context = target.getContext( '2d' );
			var size = target.width;
			var photo = image( glass.colours[ colour ].image );
			var box = glass.colours[ colour ].box || glass.box;

			context.clearRect( 0, 0, size, size );
			if ( ! photo.complete || ! photo.naturalWidth ) {
				return;
			}
			context.drawImage( photo, 0, 0, size, size );

			var mask = activeMask();
			if ( ! mask ) {
				if ( 1 === state.step ) {
					context.save();
					context.setLineDash( [ size / 80, size / 100 ] );
					context.lineWidth = size / 400;
					context.strokeStyle = 'rgba(64,58,53,.45)';
					context.strokeRect( ( box[ 0 ] - box[ 2 ] / 2 ) * size, ( box[ 1 ] - box[ 3 ] / 2 ) * size, box[ 2 ] * size, box[ 3 ] * size );
					context.restore();
				}
				return;
			}

			var art = tint( mask );
			var scale = Math.min( box[ 2 ] * size / art.width, box[ 3 ] * size / art.height );
			var width = art.width * scale * state.scale;
			var height = art.height * scale * state.scale;
			var left = box[ 0 ] * size - width / 2;
			var top = box[ 1 ] * size - height / 2;
			var slices = Math.max( 1, Math.ceil( width ) );
			// How far round the glass the widest design reaches (0 flat, 1 the visible edge).
			var wrap = Math.min( 0.75, ( width / size ) / box[ 2 ] * 0.7 );
			var edge = Math.asin( wrap );

			context.globalAlpha = 0.94;
			for ( var i = 0; i < slices; i++ ) {
				var u0 = ( Math.asin( ( i / slices * 2 - 1 ) * wrap ) / edge + 1 ) / 2;
				var u1 = ( Math.asin( ( ( i + 1 ) / slices * 2 - 1 ) * wrap ) / edge + 1 ) / 2;
				context.drawImage( art, u0 * art.width, 0, Math.max( 0.5, ( u1 - u0 ) * art.width ), art.height, left + i / slices * width, top, width / slices + 0.6, height );
			}
			context.globalAlpha = 1;
		}

		function renderPreviews() {
			var preview = state.preview;
			var colour = preview.glass.colours[ preview.colour ];

			paint( canvas, preview.glass, preview.colour );
			canvas.setAttribute( 'aria-label', fill( text.previewOf, colour.label + ' ' + preview.glass.name ) );
			$( '.rc-custom__stage-name' ).textContent = preview.glass.name;
			$( '.rc-custom__nomockup' ).hidden = ! colour.placeholder;
			$( '.rc-custom__nomockup' ).textContent = text.noMockup;

			root.querySelectorAll( '[data-paint]' ).forEach( function ( thumb ) {
				var parts = thumb.dataset.paint.split( ':' );
				var glass = config.glasses.find( function ( item ) {
					return item.key === parts[ 0 ];
				} );
				paint( thumb, glass, parts[ 1 ] || ( glass === preview.glass ? preview.colour : Object.keys( glass.colours )[ 0 ] ) );
			} );
		}

		function show( glass, colour ) {
			state.preview.glass = glass;
			state.preview.colour = colour && glass.colours[ colour ] ? colour : ( glass.colours[ state.preview.colour ] ? state.preview.colour : Object.keys( glass.colours )[ 0 ] );
			renderStageControls();
			renderPreviews();
		}

		function renderStageControls() {
			var dots = $( '[data-role="preview-colour"]' );
			var designing = 1 === state.step || 2 === state.step;
			dots.textContent = '';
			// Only the wine tumbler and champagne flute come in more than one colour: nothing to switch otherwise.
			dots.hidden = Object.keys( state.preview.glass.colours ).length < 2;
			Object.keys( state.preview.glass.colours ).forEach( function ( key ) {
				var label = state.preview.glass.colours[ key ].label;
				var button = el( 'button', { type: 'button', 'data-colour': key, title: label, 'aria-label': label, 'aria-pressed': String( key === state.preview.colour ) } );
				button.addEventListener( 'click', function () {
					show( state.preview.glass, key );
				} );
				dots.appendChild( button );
			} );

			root.querySelectorAll( '.rc-custom__thumb' ).forEach( function ( thumb ) {
				var chosen = !! state.quantities[ thumb.dataset.key ];
				thumb.setAttribute( 'aria-pressed', String( thumb.dataset.key === state.preview.glass.key ) );
				thumb.classList.toggle( 'is-chosen', chosen );
				thumb.classList.toggle( 'is-missing', designing && ! chosen );
			} );

			// During design, previewing something that isn't in the order gets a prompt to add it: a whole glass type,
			// or the other colour of a type that is only ordered in one.
			var glass = state.preview.glass;
			var chosen = state.quantities[ glass.key ];
			var shown = glass.colours[ state.preview.colour ].label.toLowerCase();
			var ordered = chosen ? Object.keys( chosen ).filter( function ( key ) {
				return chosen[ key ] > 0;
			} ).map( function ( key ) {
				return glass.colours[ key ].label.toLowerCase();
			} ) : [];
			var kind = '';
			// Not when sending new artwork: the order is fixed then.
			if ( revise || ! designing ) {
				kind = '';
			} else if ( ! chosen ) {
				kind = 'glass';
			} else if ( ! ( chosen[ state.preview.colour ] > 0 ) ) {
				kind = 'colour';
			}
			var prompt = $( '.rc-custom__missing' );

			prompt.hidden = ! kind;
			prompt.dataset.kind = kind;
			prompt.querySelector( 'p' ).textContent = 'colour' === kind ? fill( text.missingColour, glass.name, ordered.join( ' and ' ), shown ) : text.missingGlass;
			prompt.querySelector( 'button' ).textContent = 'colour' === kind ? fill( text.missingColourYes, shown ) : text.missingGlassYes;
			// Only a missing colour can be declined: go back to the colour that is in the order.
			prompt.querySelector( '.rc-custom__missing-no' ).hidden = 'colour' !== kind;
			prompt.querySelector( '.rc-custom__missing-no' ).textContent = fill( text.missingColourNo, ordered.join( ' and ' ) );
			$( '.rc-custom__canvas-wrap' ).classList.toggle( 'is-missing', !! kind );
		}

		function buildThumbs() {
			config.glasses.forEach( function ( glass ) {
				var button = el( 'button', { type: 'button', class: 'rc-custom__thumb', 'data-key': glass.key, title: glass.name, 'aria-label': glass.name }, [
					el( 'canvas', { width: '200', height: '200', 'data-paint': glass.key } ),
					el( 'span', { text: glass.name } )
				] );
				button.addEventListener( 'click', function () {
					show( glass );
				} );
				$( '.rc-custom__thumbs' ).appendChild( button );
			} );
		}

		/* ---------- Step 1: glassware ---------- */

		function buildGlasses() {
			var list = $( '.rc-custom__glasses' );

			config.glasses.forEach( function ( glass ) {
				var first = Object.keys( glass.colours )[ 0 ];
				var toggle = el( 'button', { type: 'button', class: 'rc-custom__add', text: text.add, 'aria-label': text.add + ' ' + glass.name } );
				var quantities = el( 'div', { class: 'rc-custom__quantities' } );
				var hint = el( 'p', { class: 'rc-custom__glass-hint is-warning', 'aria-live': 'polite' } );
				var pricing = el( 'button', { type: 'button', class: 'rc-custom__link', text: text.bulkPricing, 'aria-label': text.bulkPricing + ': ' + glass.name } );
				var inputs = {};
				var each = {};

				pricing.addEventListener( 'click', function () {
					openPrices( glass );
				} );

				var item = el( 'li', { class: 'rc-custom__glass' }, [
					el( 'div', { class: 'rc-custom__glass-head' }, [
						el( 'img', { src: glass.colours[ first ].image, alt: '', width: '64', height: '64', loading: 'lazy' } ),
						el( 'div', {}, [
							el( 'strong', { text: glass.name } ),
							el( 'span', { class: 'rc-custom__glass-meta' }, [ el( 'span', { text: fill( text.from, glass.min ) } ), pricing ] )
						] ),
						toggle
					] ),
					quantities,
					hint
				] );
				cards[ glass.key ] = item;

				function refresh() {
					var chosen = state.quantities[ glass.key ];
					var total = typeQuantity( glass );
					item.classList.toggle( 'is-chosen', !! chosen );
					toggle.textContent = chosen ? text.remove : text.add;
					toggle.setAttribute( 'aria-label', toggle.textContent + ' ' + glass.name );
					quantities.hidden = ! chosen;
					hint.hidden = true;

					if ( ! chosen ) {
						return;
					}
					Object.keys( each ).forEach( function ( key ) {
						each[ key ].textContent = fill( text.each, money( unitPrice( glass, key, Math.max( total, glass.min ) ) ) );
					} );
					if ( total < glass.min ) {
						hint.hidden = false;
						hint.textContent = fill( text.needMore, glass.min - total );
					} else if ( total > glass.quote_above ) {
						hint.hidden = false;
						hint.textContent = fill( text.tooMany, glass.quote_above.toLocaleString( 'en-AU' ) );
					}
				}

				Object.keys( glass.colours ).forEach( function ( key ) {
					var label = glass.colours[ key ].label;
					var input = el( 'input', { type: 'number', min: '0', step: '1', inputmode: 'numeric', value: '0', 'aria-label': glass.name + ' ' + label + ' ' + text.quantity } );
					var minus = el( 'button', { type: 'button', text: '−', 'aria-label': text.fewer + ' ' + glass.name + ' ' + label } );
					var plus = el( 'button', { type: 'button', text: '+', 'aria-label': text.more + ' ' + glass.name + ' ' + label } );
					inputs[ key ] = input;

					function set( value, rewrite ) {
						if ( ! state.quantities[ glass.key ] ) {
							return;
						}
						value = Math.max( 0, Math.min( 100000, Math.round( value ) || 0 ) );
						state.quantities[ glass.key ][ key ] = value;
						if ( rewrite ) {
							input.value = value;
						}
						refresh();
						show( glass, key );
						update();
					}

					input.addEventListener( 'input', function () {
						set( Number( input.value ), false );
					} );
					input.addEventListener( 'change', function () {
						set( Number( input.value ), true );
					} );
					// From zero, the first press jumps to whatever is still needed for the minimum.
					// Bigger steps as the quantity grows, snapped to round numbers (50, 60, 70 ... 200, 250 ... 1,000, 1,100).
					var stepFor = function ( quantity ) {
						return quantity < 200 ? 10 : ( quantity < 1000 ? 50 : 100 );
					};

					plus.addEventListener( 'click', function () {
						var current = Number( input.value ) || 0;
						var short = glass.min - typeQuantity( glass );
						var step = stepFor( current );

						set( short > 0 ? current + short : ( Math.floor( current / step ) + 1 ) * step, true );
					} );
					minus.addEventListener( 'click', function () {
						var current = Number( input.value ) || 0;
						var step = stepFor( current - 1 );

						set( Math.max( 0, Math.ceil( current / step ) * step - step ), true );
					} );

					each[ key ] = el( 'small' );
					quantities.appendChild( el( 'div', { class: 'rc-custom__qty' }, [
						el( 'span', { class: 'rc-custom__qty-head' }, [ el( 'span', { text: label } ), each[ key ] ] ),
						el( 'div', {}, [ minus, input, plus ] )
					] ) );
				} );

				toggle.addEventListener( 'click', function () {
					if ( state.quantities[ glass.key ] ) {
						delete state.quantities[ glass.key ];
					} else {
						state.quantities[ glass.key ] = {};
						Object.keys( glass.colours ).forEach( function ( key ) {
							state.quantities[ glass.key ][ key ] = key === first ? glass.min : 0;
							inputs[ key ].value = state.quantities[ glass.key ][ key ];
						} );
					}
					refresh();
					// Adding a glass previews the colour that was just added, not whichever colour was showing.
					show( glass, state.quantities[ glass.key ] ? first : undefined );
					update();
				} );

				// Lets the 'add some' prompt jump to a colour's quantity box.
				focusers[ glass.key ] = function ( colour ) {
					inputs[ colour ].focus( { preventScroll: true } );
				};

				// Lets the review step change a card's quantities (removing a line).
				appliers[ glass.key ] = function ( counts ) {
					if ( ! counts ) {
						delete state.quantities[ glass.key ];
						Object.keys( inputs ).forEach( function ( key ) {
							inputs[ key ].value = 0;
						} );
						refresh();
						return;
					}
					state.quantities[ glass.key ] = {};
					Object.keys( glass.colours ).forEach( function ( key ) {
						state.quantities[ glass.key ][ key ] = counts[ key ] || 0;
						inputs[ key ].value = state.quantities[ glass.key ][ key ];
					} );
					refresh();
				};

				refresh();
				list.appendChild( item );
			} );
		}

		function openPrices( glass ) {
			var keys = Object.keys( glass.colours );
			var starts = [];
			var head = prices.querySelector( 'thead' );
			var body = prices.querySelector( 'tbody' );
			var number = function ( value ) {
				return value.toLocaleString( 'en-AU' );
			};

			keys.forEach( function ( key ) {
				glass.colours[ key ].tiers.forEach( function ( tier ) {
					if ( tier[ 0 ] <= glass.quote_above && -1 === starts.indexOf( tier[ 0 ] ) ) {
						starts.push( tier[ 0 ] );
					}
				} );
			} );
			starts.sort( function ( a, b ) {
				return a - b;
			} );

			prices.querySelector( 'h4' ).textContent = fill( text.pricesFor, glass.name );
			head.textContent = '';
			body.textContent = '';
			head.appendChild( el( 'tr', {}, [ el( 'th', { scope: 'col', text: text.qtyColumn } ) ].concat( keys.map( function ( key ) {
				return el( 'th', { scope: 'col', text: glass.colours[ key ].label } );
			} ) ) ) );
			starts.forEach( function ( start, index ) {
				var end = index + 1 < starts.length ? starts[ index + 1 ] - 1 : glass.quote_above;
				body.appendChild( el( 'tr', {}, [ el( 'th', { scope: 'row', text: number( start ) + ' – ' + number( end ) } ) ].concat( keys.map( function ( key ) {
					return el( 'td', { text: money( unitPrice( glass, key, start ) ) } );
				} ) ) ) );
			} );
			body.appendChild( el( 'tr', {}, [
				el( 'th', { scope: 'row', text: fill( text.overQty, number( glass.quote_above ) ) } ),
				el( 'td', { colspan: String( keys.length ), text: text.requestQuote } )
			] ) );
			var allPrinted = keys.every( function ( key ) {
				return glass.colours[ key ].printed;
			} );
			prices.querySelector( 'p' ).textContent = allPrinted ? text.notePrinted : fill( config.feePerUnit ? text.noteUnit : text.noteOrder, money( config.printFee ) );
			prices.showModal();
		}

		/* ---------- Step 2: design ---------- */

		function isWhite( hex ) {
			return '#FFFFFF' === hex.toUpperCase();
		}

		function toCmyk( hex ) {
			var rgb = [ 1, 3, 5 ].map( function ( at ) {
				return parseInt( hex.slice( at, at + 2 ), 16 ) / 255;
			} );
			var k = 1 - Math.max.apply( null, rgb );
			return rgb.map( function ( channel ) {
				return k < 1 ? Math.round( ( 1 - channel - k ) / ( 1 - k ) * 100 ) : 0;
			} ).concat( Math.round( k * 100 ) );
		}

		// An on-screen approximation: real print colour depends on ink and material.
		function fromCmyk( values ) {
			var k = values[ 3 ] / 100;
			return '#' + values.slice( 0, 3 ).map( function ( value ) {
				return ( '0' + Math.round( 255 * ( 1 - value / 100 ) * ( 1 - k ) ).toString( 16 ) ).slice( -2 );
			} ).join( '' ).toUpperCase();
		}

		// White is its own ink, so it has no CMYK mix to quote.
		function inkLabel() {
			if ( isWhite( state.ink.hex ) ) {
				return state.ink.name;
			}
			var values = state.ink.cmyk || toCmyk( state.ink.hex );
			return state.ink.name + ' (C ' + values[ 0 ] + ', M ' + values[ 1 ] + ', Y ' + values[ 2 ] + ', K ' + values[ 3 ] + ')';
		}

		function fillCmyk() {
			var values = toCmyk( state.ink.hex );
			$( '.rc-custom__colour-input' ).value = state.ink.hex.toLowerCase();
			root.querySelectorAll( '[data-cmyk]' ).forEach( function ( field, index ) {
				field.value = values[ index ];
			} );
		}

		function channelValue( field ) {
			return Math.max( 0, Math.min( 100, Math.round( Number( field.value ) ) || 0 ) );
		}

		function customInk() {
			var values = Array.prototype.map.call( root.querySelectorAll( '[data-cmyk]' ), channelValue );
			var hex = fromCmyk( values );
			var white = config.colours.find( function ( ink ) {
				return isWhite( ink.hex );
			} );
			state.ink = isWhite( hex ) && white ? white : { name: text.custom, hex: hex, cmyk: values };
			$( '.rc-custom__colour-input' ).value = hex.toLowerCase();
			renderPreviews();
			update();
		}

		function setStatus( message, type ) {
			var status = $( '.rc-custom__status' );
			status.hidden = ! message;
			status.textContent = message || '';
			status.className = 'rc-custom__status' + ( type ? ' is-' + type : '' );
		}

		function clearFile() {
			fileRun++;
			state.upload = null;
			state.file = null;
			state.multiColour = false;
			state.fileName = '';
			$( '.rc-custom__file' ).value = '';
			$( '[data-action="clear-file"]' ).hidden = true;
			setStatus( '' );
		}

		function takeFile( file ) {
			if ( ! file ) {
				return;
			}
			clearFile();
			var run = fileRun;
			setStatus( text.checking );
			renderPreviews();
			update();

			window.rowdyCrowdArtwork.fromFile( file, config ).then( function ( result ) {
				if ( run !== fileRun ) {
					return;
				}
				state.upload = result.mask;
				state.file = file;
				state.fileName = file.name;
				state.multiColour = !! result.mask.multiColour;
				$( '[data-action="clear-file"]' ).hidden = false;
				setStatus( fill( text.fileOk, file.name ) + ( result.pages > 1 ? ' ' + text.pdfPages : '' ) + ( state.multiColour ? ' ' + text.multiColour : '' ), state.multiColour ? 'warn' : 'ok' );
				renderPreviews();
				update();
			} ).catch( function ( error ) {
				if ( run !== fileRun ) {
					return;
				}
				setStatus( fill( text[ error.code ] || text.unreadable, error.detail, config.minPixels ), 'error' );
			} );
		}

		// Google loads each font when it is first picked; the list itself only needs the font names (see Catalogue::fonts_preview_url).
		var fontLoads = {};

		function ensureFont( font ) {
			if ( ! fontLoads[ font.name ] ) {
				fontLoads[ font.name ] = new Promise( function ( resolve ) {
					var link = el( 'link', { rel: 'stylesheet', href: font.css } );
					link.onload = resolve;
					link.onerror = resolve;
					document.head.appendChild( link );
				} );
			}

			return fontLoads[ font.name ];
		}

		function refreshText() {
			var run = ++textRun;
			var font = state.font;

			ensureFont( font ).then( function () {
				return window.rowdyCrowdArtwork.fromText( state.message, font );
			} ).then( function ( mask ) {
				if ( run !== textRun ) {
					return;
				}
				state.textMask = mask;
				renderPreviews();
				update();
			} );
		}

		// Marks one swatch as chosen and shows the CMYK fields only for a custom colour.
		function chooseSwatch( chosen ) {
			Array.prototype.forEach.call( chosen.parentNode.children, function ( other ) {
				other.setAttribute( 'aria-pressed', String( other === chosen ) );
			} );
			var custom = chosen.classList.contains( 'rc-custom__swatch-custom' );
			chosen.parentNode.querySelector( '.rc-custom__swatch-custom' ).setAttribute( 'aria-expanded', String( custom ) );
			$( '.rc-custom__mix' ).hidden = ! custom;
		}

		function buildDesign() {
			root.querySelectorAll( '.rc-custom__tab' ).forEach( function ( tab ) {
				tab.addEventListener( 'click', function () {
					state.mode = tab.dataset.mode;
					root.querySelectorAll( '.rc-custom__tab' ).forEach( function ( other ) {
						other.setAttribute( 'aria-pressed', String( other === tab ) );
					} );
					root.querySelectorAll( '[data-pane]' ).forEach( function ( pane ) {
						pane.hidden = pane.dataset.pane !== state.mode;
					} );
					renderPreviews();
					update();
				} );
			} );

			var drop = $( '.rc-custom__drop' );
			$( '.rc-custom__file' ).addEventListener( 'change', function ( event ) {
				takeFile( event.target.files[ 0 ] );
			} );
			[ 'dragenter', 'dragover' ].forEach( function ( type ) {
				drop.addEventListener( type, function ( event ) {
					event.preventDefault();
					drop.classList.add( 'is-over' );
				} );
			} );
			[ 'dragleave', 'drop' ].forEach( function ( type ) {
				drop.addEventListener( type, function ( event ) {
					event.preventDefault();
					drop.classList.remove( 'is-over' );
				} );
			} );
			drop.addEventListener( 'drop', function ( event ) {
				takeFile( event.dataTransfer.files[ 0 ] );
			} );
			$( '[data-action="clear-file"]' ).addEventListener( 'click', function () {
				clearFile();
				renderPreviews();
				update();
			} );

			var message = $( '#rc-custom-message' );
			message.addEventListener( 'input', function () {
				var lines = message.value.split( '\n' );
				if ( lines.length > 3 ) {
					message.value = lines.slice( 0, 3 ).join( '\n' );
				}
				state.message = message.value;
				refreshText();
			} );

			config.fonts.forEach( function ( font ) {
				var button = el( 'button', { type: 'button', 'aria-pressed': String( font === state.font ), text: font.name } );
				button.style.fontFamily = '"' + font.name + '"';
				button.style.fontWeight = font.weight;
				button.addEventListener( 'click', function () {
					state.font = font;
					Array.prototype.forEach.call( button.parentNode.children, function ( other ) {
						other.setAttribute( 'aria-pressed', String( other === button ) );
					} );
					refreshText();
				} );
				button.dataset.name = font.name.toLowerCase();
				$( '.rc-custom__fonts' ).appendChild( button );
			} );

			$( '.rc-custom__font-search' ).addEventListener( 'input', function ( event ) {
				var term = event.target.value.trim().toLowerCase();
				var shown = 0;

				$( '.rc-custom__fonts' ).querySelectorAll( 'button' ).forEach( function ( button ) {
					button.hidden = '' !== term && -1 === button.dataset.name.indexOf( term );
					shown += button.hidden ? 0 : 1;
				} );
				$( '.rc-custom__nofonts' ).hidden = 0 !== shown;
				$( '.rc-custom__nofonts' ).textContent = text.noFonts;
			} );

			config.colours.forEach( function ( ink ) {
				var button = el( 'button', { type: 'button', title: ink.name, 'aria-label': ink.name, 'aria-pressed': String( ink === state.ink ) } );
				button.style.setProperty( '--swatch', ink.hex );
				button.addEventListener( 'click', function () {
					state.ink = ink;
					chooseSwatch( button );
					fillCmyk();
					renderPreviews();
					update();
				} );
				$( '.rc-custom__swatches' ).appendChild( button );
			} );

			var custom = el( 'button', { type: 'button', class: 'rc-custom__swatch-custom', title: text.customColour, 'aria-label': text.customColour, 'aria-pressed': 'false', 'aria-expanded': 'false', 'aria-controls': 'rc-custom-mix' } );
			custom.addEventListener( 'click', function () {
				chooseSwatch( custom );
				// Start the mix from whatever colour was showing.
				customInk();
			} );
			$( '.rc-custom__swatches' ).appendChild( custom );

			fillCmyk();
			// The picker works in RGB: its colour is converted to the CMYK fields, which stay the source of truth.
			$( '.rc-custom__colour-input' ).addEventListener( 'input', function ( event ) {
				var values = toCmyk( event.target.value.toUpperCase() );

				root.querySelectorAll( '[data-cmyk]' ).forEach( function ( field, index ) {
					field.value = values[ index ];
				} );
				customInk();
			} );
			root.querySelectorAll( '[data-cmyk]' ).forEach( function ( field ) {
				field.addEventListener( 'input', customInk );
				field.addEventListener( 'change', function () {
					field.value = channelValue( field );
				} );
			} );

			$( '.rc-custom__double' ).addEventListener( 'change', function ( event ) {
				state.doubleSided = event.target.checked;
				update();
			} );

			var size = $( '#rc-custom-size' );
			size.addEventListener( 'input', function () {
				state.scale = Number( size.value ) / 100;
				$( '.rc-custom__size-value' ).textContent = size.value + '%';
				renderPreviews();
			} );
		}

		/* ---------- Step 3: details ---------- */

		function isoDate( daysAhead ) {
			var now = new Date();
			now.setDate( now.getDate() + daysAhead );
			return new Date( now.getTime() - now.getTimezoneOffset() * 60000 ).toISOString().slice( 0, 10 );
		}

		function earliest() {
			return isoDate( config.minLeadDays );
		}

		function checkDate() {
			var alert = $( '[data-role="date-alert"]' );
			var message = '';
			if ( dateField.value ) {
				if ( dateField.value < earliest() ) {
					message = fill( text.tooSoon, config.minLeadDays );
				} else if ( dateField.value < isoDate( config.leadDays ) ) {
					message = fill( text.rush, config.leadDays );
				}
			}
			alert.hidden = ! message;
			alert.textContent = message;
		}

		/* ---------- Step 4: review ---------- */

		function renderReview() {
			var current = order();
			var rows = $( '.rc-custom__summary tbody' );
			var facts = $( '.rc-custom__facts' );

			rows.textContent = '';
			facts.textContent = '';

			function row( label, detail, amount, className, line ) {
				var cell = el( 'td', { class: 'rc-custom__remove-cell' } );
				var thumb = line ? el( 'canvas', { width: '160', height: '160', class: 'rc-custom__row-thumb', 'data-paint': line.glass.key + ':' + line.colour, role: 'img', 'aria-label': fill( text.previewOf, label ) } ) : null;

				if ( line ) {
					var remove = el( 'button', { type: 'button', class: 'rc-custom__remove-line', text: text.removeLine, 'aria-label': text.removeLine + ' ' + label } );
					remove.addEventListener( 'click', function () {
						removeLine( line );
					} );
					cell.appendChild( remove );
				}

				rows.appendChild( el( 'tr', { class: className || '' }, [
					el( 'th', { scope: 'row' }, [ el( 'div', { class: 'rc-custom__row' }, ( thumb ? [ thumb ] : [] ).concat( [ el( 'div', {}, [ el( 'span', { text: label } ), el( 'small', { text: detail } ) ] ) ] ) ) ] ),
					el( 'td', { text: amount } ),
					cell
				] ) );
			}

			current.lines.forEach( function ( line ) {
				var label = line.colour && line.glass.colours[ line.colour ].label + ' ' + line.glass.name;
				row( label, line.count.toLocaleString( 'en-AU' ) + ' × ' + money( line.price ) + ( line.printed ? ', ' + text.inclPrint : '' ), money( line.amount ), '', line );
			} );
			if ( current.extra ) {
				row( text.doubleSidedRow, text.doubleBack, money( current.extra ) );
			}
			if ( current.feeUnits ) {
				row( text.printFee, config.feePerUnit ? current.feeUnits.toLocaleString( 'en-AU' ) + ' × ' + money( config.printFee ) : '', money( current.fee ) );
			}

			[
				[ text.design, 'upload' === state.mode ? text.artwork + ': ' + state.fileName + ( state.multiColour ? ' (' + text.multiColourShort + ')' : '' ) : text.message + ' (' + state.font.name + '): ' + state.message.trim() ],
				[ text.printColour, inkLabel() ],
				state.doubleSided ? [ text.printing, text.bothSides ] : null,
				// Only what differs from the defaults is worth a line.
				Math.round( state.scale * 100 ) === 100 ? null : [ text.size, Math.round( state.scale * 100 ) + '%' ],
				[ text.eventDate, dateField.value ? new Date( dateField.value + 'T00:00:00' ).toLocaleDateString( 'en-AU', { day: 'numeric', month: 'long', year: 'numeric' } ) : text.notGiven ],
				$( '#rc-custom-notes' ).value.trim() ? [ text.notes, $( '#rc-custom-notes' ).value.trim() ] : null
			].filter( Boolean ).forEach( function ( fact ) {
				facts.appendChild( el( 'dt', { text: fact[ 0 ] } ) );
				facts.appendChild( el( 'dd', { text: fact[ 1 ] } ) );
			} );

			renderPreviews();
		}

		// Takes one line out of the order. The review is rebuilt, or the customer is sent back a step when a
		// glass type drops under its minimum or nothing is left.
		function removeLine( line ) {
			var counts = Object.assign( {}, state.quantities[ line.glass.key ] );
			var left;

			counts[ line.colour ] = 0;
			left = Object.keys( counts ).reduce( function ( sum, key ) {
				return sum + counts[ key ];
			}, 0 );
			appliers[ line.glass.key ]( left ? counts : null );

			if ( ! state.quantities[ state.preview.glass.key ] && order().lines.length ) {
				state.preview = { glass: order().lines[ 0 ].glass, colour: order().lines[ 0 ].colour };
			}
			go( 3 );
		}

		/* ---------- One custom design at a time ---------- */

		// The printer takes one design at a time, so a cart that already holds one gets an overlay with a way forward.
		function checkCart() {
			var lock = $( '.rc-custom__lock' );
			var blocked = [ $( '.rc-custom__steps' ), $( '.rc-custom__body' ) ];

			fetch( config.api + 'cart', { credentials: 'same-origin', cache: 'no-store' } ).then( function ( response ) {
				return response.ok ? response.json() : { design: 0 };
			} ).then( function ( cart ) {
				if ( ! cart.design ) {
					return;
				}
				lock.querySelector( '.rc-custom__lock-checkout' ).href = cart.checkout_url;
				lock.hidden = false;
				blocked.forEach( function ( part ) {
					part.inert = true;
				} );
				lock.querySelector( '.rc-custom__lock-checkout' ).focus( { preventScroll: true } );

				var remove = lock.querySelector( '[data-action="lock-remove"]' );
				remove.addEventListener( 'click', function () {
					remove.disabled = true;
					remove.textContent = text.lockRemoving;
					fetch( config.api + 'cart', { method: 'DELETE', credentials: 'same-origin' } ).then( function ( response ) {
						if ( ! response.ok ) {
							throw new Error( 'failed' );
						}
						lock.hidden = true;
						blocked.forEach( function ( part ) {
							part.inert = false;
						} );
						// Refresh the header cart count where WooCommerce's script is present.
						if ( window.jQuery ) {
							window.jQuery( document.body ).trigger( 'wc_fragment_refresh' );
						}
					} ).catch( function () {
						remove.disabled = false;
						remove.textContent = text.lockRemove;
					} );
				} );
			} ).catch( function () {} );
		}

		/* ---------- Navigation ---------- */

		function say( message, type ) {
			notice.hidden = ! message;
			notice.textContent = message || '';
			notice.className = 'rc-custom__message' + ( type ? ' is-' + type : '' );
		}

		function update() {
			var current = order();
			var alert = $( '[data-role="colour-alert"]' );

			$( '.rc-custom__colour-name' ).textContent = state.ink.name;
			alert.hidden = ! whiteOnWhite();
			alert.textContent = text.whiteOnWhite;
			// The date step can't be passed without a valid date.
			nextButton.disabled = 2 === state.step && !! problem( 2 );
			$( '.rc-custom__total strong' ).textContent = current.needsQuote ? text.requestQuote : money( current.total );
			$( '.rc-custom__total small' ).hidden = current.needsQuote;
			// What printing on both sides would add to this order, shown beside the switch.
			doubleCostLabel.textContent = current.doubleCost > 0 && ! current.needsQuote ? '(+' + money( current.doubleCost ) + ')' : '';
			backButton.hidden = 0 === state.step;
			// "Just want blanks?" only makes sense on the first step.
			blanksLink.hidden = 0 !== state.step;
			nextButton.textContent = revise ? text.sendRevision : ( state.step < 3 ? text.next : ( current.needsQuote ? text.requestQuote : text.addToCart ) );
			nextButton.disabled = nextButton.disabled || busy;

			root.querySelectorAll( '.rc-custom__step' ).forEach( function ( button, index ) {
				button.classList.toggle( 'is-current', index === state.step );
				button.classList.toggle( 'is-done', index < state.step && ! problem( index ) );
				if ( index === state.step ) {
					button.setAttribute( 'aria-current', 'step' );
				} else {
					button.removeAttribute( 'aria-current' );
				}
			} );
			say( '' );
		}

		function go( step ) {
			// Sending new artwork only has the design step.
			step = revise ? 1 : step;

			var blocked = firstProblemBefore( step );
			var target = -1 === blocked ? step : blocked;

			var moved = target !== state.step;

			state.step = target;
			// Start designing on a glass that is actually being ordered.
			if ( moved && target > 0 && ! state.quantities[ state.preview.glass.key ] && order().lines.length ) {
				state.preview = { glass: order().lines[ 0 ].glass, colour: order().lines[ 0 ].colour };
			}
			root.querySelectorAll( '.rc-custom__view' ).forEach( function ( view ) {
				view.hidden = Number( view.dataset.view ) !== target;
			} );
			renderStageControls();
			update();
			if ( 3 === target ) {
				renderReview();
			} else {
				renderPreviews();
			}
			root.dataset.step = target;
			if ( -1 !== blocked ) {
				say( problem( blocked ), 'error' );
			}
			// Bring the top of the wizard back into view after a long step.
			if ( moved && root.getBoundingClientRect().top < 0 ) {
				root.scrollIntoView( { block: 'start', behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
			}
		}

		root.querySelectorAll( '.rc-custom__step' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				go( Number( button.dataset.go ) );
			} );
		} );

		backButton.addEventListener( 'click', function () {
			go( state.step - 1 );
		} );

		nextButton.addEventListener( 'click', function () {
			if ( problem( state.step ) ) {
				say( problem( state.step ), 'error' );
			} else if ( revise ) {
				submit();
			} else if ( state.step < 3 ) {
				go( state.step + 1 );
			} else if ( order().needsQuote ) {
				window.location.href = config.quoteUrl;
			} else if ( ! approve.checked ) {
				say( text.needApproval, 'error' );
				approve.focus();
			} else {
				submit();
			}
		} );

		function submit() {
			if ( busy ) {
				return;
			}
			busy = true;
			nextButton.disabled = true;
			nextButton.textContent = revise ? text.sending : text.adding;
			say( '' );

			send( revise ? 'revisions' : 'orders' ).then( function ( data ) {
				if ( revise ) {
					root.querySelector( '.rc-custom__body' ).replaceWith( el( 'p', { class: 'rc-custom__done', role: 'status', text: text.revisionDone } ) );
					root.querySelector( '.rc-custom__steps' ).hidden = true;
					return;
				}
				window.location.href = data.checkout_url || data.cart_url;
			} ).catch( function ( error ) {
				busy = false;
				update();
				say( error.message || text.serverError, 'error' );
			} );
		}

		/* ---------- Sending ---------- */

		function payload() {
			var current = order();

			return {
				mode: state.mode,
				message: state.message,
				font: state.font.name,
				ink: { name: state.ink.name, hex: state.ink.hex, cmyk: state.ink.cmyk || toCmyk( state.ink.hex ) },
				scale: state.scale,
				lines: current.lines.map( function ( line ) {
					return { glass: line.glass.key, colour: line.colour, qty: line.count };
				} ),
				eventDate: dateField.value,
				notes: $( '#rc-custom-notes' ).value,
				multiColour: 'upload' === state.mode && !! state.multiColour,
				doubleSided: state.doubleSided,
				approved: approve.checked
			};
		}

		function toBase64( blob ) {
			return new Promise( function ( resolve, reject ) {
				var reader = new FileReader();
				reader.onload = function () {
					resolve( String( reader.result ).split( ',' )[ 1 ] || '' );
				};
				reader.onerror = reject;
				reader.readAsDataURL( blob );
			} );
		}

		function toBlob( target ) {
			return new Promise( function ( resolve ) {
				target.toBlob( resolve, 'image/png' );
			} );
		}

		// Waits for a glass photo, then paints it with the design and returns a PNG.
		function mockup( glass, colour ) {
			var photo = image( glass.colours[ colour ].image );
			var ready = photo.complete && photo.naturalWidth ? Promise.resolve() : new Promise( function ( resolve ) {
				photo.addEventListener( 'load', resolve );
				photo.addEventListener( 'error', resolve );
			} );

			return ready.then( function () {
				var target = document.createElement( 'canvas' );
				target.width = 700;
				target.height = 700;
				paint( target, glass, colour );
				return toBlob( target );
			} );
		}

		function post( endpoint, form, withNonce ) {
			return fetch( config.api + endpoint, {
				method: 'POST',
				body: form,
				credentials: 'same-origin',
				headers: withNonce ? { 'X-WP-Nonce': config.nonce } : {}
			} ).then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				}, function () {
					return { ok: false, data: null };
				} );
			}, function () {
				throw new Error( text.networkError );
			} ).then( function ( result ) {
				if ( result.ok ) {
					return result.data;
				}
				// A cached page can hold an out of date nonce; guests don't need one.
				if ( withNonce && result.data && 'rest_cookie_invalid_nonce' === result.data.code ) {
					return post( endpoint, form, false );
				}
				throw new Error( result.data && result.data.message ? result.data.message : text.serverError );
			} );
		}

		function send( endpoint ) {
			var form = new FormData();
			var lines = revise ? revise.lines.map( function ( line ) {
				return { glass: config.glasses.find( function ( glass ) {
					return glass.key === line.glass;
				} ), colour: line.colour };
			} ) : order().lines;
			var mask = activeMask();

			form.append( 'payload', JSON.stringify( payload() ) );

			if ( revise ) {
				form.append( 'design', revise.design );
				form.append( 'key', revise.key );
			}
			// Files go as base64 text: the host's firewall blocks random binary uploads as attacks.
			var attach = function ( field, blob, name ) {
				return toBase64( blob ).then( function ( encoded ) {
					form.append( field + '_b64', encoded );
					if ( name ) {
						form.append( field + '_name', name );
					}
				} );
			};
			var work = [];

			if ( 'upload' === state.mode && state.file ) {
				work.push( attach( 'artwork', state.file, state.file.name ) );
			}

			work.push( toBlob( tint( mask ) ).then( function ( blob ) {
				return attach( 'preview', blob );
			} ) );

			lines.forEach( function ( line ) {
				work.push( mockup( line.glass, line.colour ).then( function ( file ) {
					return attach( 'mockup_' + line.glass.key + '_' + line.colour, file );
				} ) );
			} );

			return Promise.all( work ).then( function () {
				return post( endpoint, form, true );
			} );
		}

		dateField.min = earliest();
		[ 'input', 'change' ].forEach( function ( type ) {
			dateField.addEventListener( type, function () {
				checkDate();
				update();
			} );
		} );

		$( '[data-action="add-missing"]' ).addEventListener( 'click', function () {
			var card = cards[ state.preview.glass.key ];
			var colourKind = 'colour' === $( '.rc-custom__missing' ).dataset.kind;
			var colour = state.preview.colour;
			var glassKey = state.preview.glass.key;

			go( 0 );
			card.scrollIntoView( { block: 'center', behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
			if ( colourKind ) {
				focusers[ glassKey ]( colour );
			} else {
				card.querySelector( '.rc-custom__add' ).focus( { preventScroll: true } );
			}
		} );

		$( '[data-action="dismiss-missing"]' ).addEventListener( 'click', function () {
			var glass = state.preview.glass;
			var chosen = state.quantities[ glass.key ] || {};
			var back = Object.keys( chosen ).find( function ( key ) {
				return chosen[ key ] > 0;
			} );

			if ( back ) {
				show( glass, back );
			}
		} );

		$( '[data-action="close-prices"]' ).addEventListener( 'click', function () {
			prices.close();
		} );
		// A click on the backdrop closes the popup too.
		prices.addEventListener( 'click', function ( event ) {
			if ( event.target === prices ) {
				prices.close();
			}
		} );

		// Fills colour, size and message from saved design values (revising).
		function applySaved( saved ) {
			var swatch;

			config.colours.forEach( function ( ink, index ) {
				if ( ink.hex.toUpperCase() === saved.ink.hex.toUpperCase() && ink.name === saved.ink.name ) {
					swatch = root.querySelectorAll( '.rc-custom__swatches button' )[ index ];
				}
			} );
			if ( swatch ) {
				swatch.click();
			} else {
				$( '.rc-custom__swatch-custom' ).click();
				root.querySelectorAll( '[data-cmyk]' ).forEach( function ( field, index ) {
					field.value = ( saved.ink.cmyk || toCmyk( saved.ink.hex ) )[ index ];
				} );
				customInk();
			}

			$( '#rc-custom-size' ).value = Math.round( saved.scale * 100 );
			$( '#rc-custom-size' ).dispatchEvent( new Event( 'input' ) );

			if ( 'text' === saved.mode ) {
				$( '.rc-custom__tab[data-mode="text"]' ).click();
				$( '#rc-custom-message' ).value = saved.message;
				state.message = saved.message;
				state.font = config.fonts.find( function ( font ) {
					return font.name === saved.font;
				} ) || state.font;
				root.querySelectorAll( '.rc-custom__fonts button' ).forEach( function ( button ) {
					button.setAttribute( 'aria-pressed', String( button.textContent === state.font.name ) );
				} );
				refreshText();
			}
		}

		// Fills the design step with what the customer sent before, for a revision.
		function startRevision() {
			root.classList.add( 'rc-custom--revise' );
			revise.lines.forEach( function ( line ) {
				state.quantities[ line.glass ] = state.quantities[ line.glass ] || {};
				state.quantities[ line.glass ][ line.colour ] = line.qty;
			} );
			state.preview = { glass: config.glasses[ 0 ], colour: revise.lines[ 0 ].colour };

			if ( revise.note ) {
				$( '[data-role="staff-note"]' ).hidden = false;
				$( '[data-role="staff-note"]' ).textContent = text.staffNote + ': ' + revise.note;
			}

			state.doubleSided = !! revise.params.double_sided;
			applySaved( revise.params );
		}

		// Reads ?glass=&colour=&qty= from a range page and starts on the design step with that glass in the order.
		function startFromRange() {
			var query = new URLSearchParams( window.location.search );
			var glass = config.glasses.find( function ( item ) {
				return item.key === query.get( 'glass' );
			} );

			if ( ! glass ) {
				return false;
			}

			var colour = glass.colours[ query.get( 'colour' ) ] ? query.get( 'colour' ) : Object.keys( glass.colours )[ 0 ];
			var counts = {};

			counts[ colour ] = Math.max( glass.min, parseInt( query.get( 'qty' ), 10 ) || glass.min );
			appliers[ glass.key ]( counts );
			state.preview = { glass: glass, colour: colour };

			return true;
		}

		buildThumbs();
		buildGlasses();
		buildDesign();
		show( state.preview.glass, state.preview.colour );

		if ( revise ) {
			startRevision();
		} else {
			checkCart();
			prefilled = startFromRange();
		}

		go( revise || prefilled ? 1 : 0 );
		root.classList.add( 'is-ready' );
	}

	document.querySelectorAll( '.rc-custom' ).forEach( init );
}() );
