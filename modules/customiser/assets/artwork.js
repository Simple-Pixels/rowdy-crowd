/**
 * Turns an upload or a typed message into a one-colour "ink mask": a trimmed canvas whose
 * alpha channel is the artwork. The preview then fills the mask with the print colour.
 *
 * These checks run in the browser to help the customer. They are not a security control:
 * the file must be validated again on the server once uploads are stored.
 */
( function () {
	'use strict';

	var WORK_SIZE = 1600;

	function ArtworkError( code, detail ) {
		this.code = code;
		this.detail = detail;
	}

	function makeCanvas( width, height ) {
		var canvas = document.createElement( 'canvas' );
		canvas.width = Math.max( 1, Math.round( width ) );
		canvas.height = Math.max( 1, Math.round( height ) );
		return canvas;
	}

	function loadImage( blob ) {
		return new Promise( function ( resolve, reject ) {
			var url = URL.createObjectURL( blob );
			var image = new Image();
			image.onload = function () {
				URL.revokeObjectURL( url );
				resolve( image );
			};
			image.onerror = function () {
				URL.revokeObjectURL( url );
				reject( new ArtworkError( 'unreadable' ) );
			};
			image.src = url;
		} );
	}

	function drawScaled( image, width, height ) {
		var scale = Math.min( 1, WORK_SIZE / Math.max( width, height ) );
		var canvas = makeCanvas( width * scale, height * scale );
		canvas.getContext( '2d' ).drawImage( image, 0, 0, canvas.width, canvas.height );
		return { canvas: canvas, scale: scale };
	}

	function clamp( value ) {
		return Math.max( 0, Math.min( 1, value ) );
	}

	/**
	 * Adds one inked pixel to the colour tally. Shades of one hue count as one colour,
	 * very pale pixels are ignored, and blacks and greys count as "neutral".
	 */
	function tally( counts, r, g, b ) {
		var max = Math.max( r, g, b );
		var spread = max - Math.min( r, g, b );
		var saturation = max ? spread / max : 0;

		if ( max < 40 || ( saturation < 0.22 && max < 216 ) ) {
			counts.neutral++;
		} else if ( saturation >= 0.22 ) {
			var hue = max === r ? ( g - b ) / spread : ( max === g ? 2 + ( b - r ) / spread : 4 + ( r - g ) / spread );
			counts.hues[ Math.floor( ( ( hue * 60 + 360 ) % 360 ) / 10 ) ]++;
		}
	}

	// Share of tallied pixels that don't belong to the main colour.
	function otherColours( counts ) {
		var chromatic = counts.hues.reduce( function ( sum, count ) {
			return sum + count;
		}, 0 );
		var total = chromatic + counts.neutral;

		if ( ! total ) {
			return 0;
		}
		if ( counts.neutral >= chromatic ) {
			return chromatic / total;
		}

		// The busiest 70 degree stretch of the colour wheel is the main colour.
		var best = 0;
		for ( var start = 0; start < 36; start++ ) {
			var inside = 0;
			for ( var step = 0; step < 7; step++ ) {
				inside += counts.hues[ ( start + step ) % 36 ];
			}
			best = Math.max( best, inside );
		}

		return ( total - best ) / total;
	}

	// Colour of a picture's background: the four corners when they agree, otherwise white.
	function cornerColour( data, width, height ) {
		var spots = [ 0, width - 1, ( height - 1 ) * width, height * width - 1 ].map( function ( pixel ) {
			var at = pixel * 4;
			return [ data[ at ], data[ at + 1 ], data[ at + 2 ] ];
		} );
		var average = [ 0, 1, 2 ].map( function ( channel ) {
			return spots.reduce( function ( sum, spot ) {
				return sum + spot[ channel ];
			}, 0 ) / spots.length;
		} );
		var agree = spots.every( function ( spot ) {
			return Math.hypot( spot[ 0 ] - average[ 0 ], spot[ 1 ] - average[ 1 ], spot[ 2 ] - average[ 2 ] ) < 30;
		} );

		return agree ? average : [ 255, 255, 255 ];
	}

	/**
	 * Checks that a canvas holds one colour (any shades of it) and returns its trimmed ink
	 * mask, flattened so every shade prints solid. The background (white, or the colour in the picture's corners) is
	 * knocked out, unless the whole design is white on a transparent file. More than one colour is not an error: the
	 * mask is flagged (`multiColour`) and the team recreates the logo in the chosen colour.
	 */
	function toMask( source ) {
		var width = source.width;
		var height = source.height;
		var context = source.getContext( '2d', { willReadFrequently: true } );
		var image = context.getImageData( 0, 0, width, height );
		var data = image.data;
		var pixels = width * height;
		var clear = 0;
		var i;

		for ( i = 0; i < data.length; i += 4 ) {
			if ( data[ i + 3 ] < 20 ) {
				clear++;
			}
		}

		var transparent = clear / pixels > 0.005;

		if ( ! transparent ) {
			// Put any stray transparency on white so it counts as background.
			for ( i = 0; i < data.length; i += 4 ) {
				var a = data[ i + 3 ] / 255;
				data[ i ] = data[ i ] * a + 255 * ( 1 - a );
				data[ i + 1 ] = data[ i + 1 ] * a + 255 * ( 1 - a );
				data[ i + 2 ] = data[ i + 2 ] * a + 255 * ( 1 - a );
				data[ i + 3 ] = 255;
			}
		}

		var bg = transparent ? [ 255, 255, 255 ] : cornerColour( data, width, height );
		var mask = new Uint8ClampedArray( pixels );
		var distances = new Float32Array( pixels );
		var counts = { neutral: 0, hues: new Array( 36 ).fill( 0 ) };
		var furthest = 0;
		var solid = 0;
		var coloured = 0;
		var inked = 0;

		for ( i = 0; i < data.length; i += 4 ) {
			var distance = Math.hypot( bg[ 0 ] - data[ i ], bg[ 1 ] - data[ i + 1 ], bg[ 2 ] - data[ i + 2 ] );
			distances[ i / 4 ] = distance;
			if ( data[ i + 3 ] > 140 ) {
				solid++;
				furthest = Math.max( furthest, distance );
				if ( distance > 40 ) {
					coloured++;
				}
			}
		}

		var allWhite = transparent && coloured < solid * 0.05;
		// Distance from the background at which a pixel prints fully solid. Below 25 is background (JPEG noise, off-white).
		var full = Math.max( 60, Math.min( 90, furthest * 0.4 ) );

		for ( i = 0; i < data.length; i += 4 ) {
			var cover = transparent ? clamp( ( data[ i + 3 ] - 40 ) / 100 ) : 1;
			if ( ! allWhite ) {
				cover *= clamp( ( distances[ i / 4 ] - 25 ) / ( full - 25 ) );
			}
			mask[ i / 4 ] = Math.round( cover * 255 );
			if ( cover > 0.15 ) {
				inked++;
			}
			if ( cover > 0.9 && ! allWhite ) {
				tally( counts, data[ i ], data[ i + 1 ], data[ i + 2 ] );
			}
		}

		if ( inked < pixels * 0.001 ) {
			throw new ArtworkError( 'blank' );
		}
		var multi = otherColours( counts ) > 0.06;

		var left = width;
		var topEdge = height;
		var right = 0;
		var bottom = 0;
		var x;
		var y;

		for ( y = 0; y < height; y++ ) {
			for ( x = 0; x < width; x++ ) {
				if ( mask[ y * width + x ] > 20 ) {
					left = Math.min( left, x );
					right = Math.max( right, x );
					topEdge = Math.min( topEdge, y );
					bottom = Math.max( bottom, y );
				}
			}
		}

		var out = context.createImageData( width, height );
		for ( i = 0; i < pixels; i++ ) {
			out.data[ i * 4 + 3 ] = mask[ i ];
		}
		context.putImageData( out, 0, 0 );

		var trimmed = makeCanvas( right - left + 1, bottom - topEdge + 1 );
		trimmed.getContext( '2d' ).drawImage( source, left, topEdge, trimmed.width, trimmed.height, 0, 0, trimmed.width, trimmed.height );

		trimmed.multiColour = multi;

		return trimmed;
	}

	function fromPng( file, options ) {
		return loadImage( file ).then( function ( image ) {
			var scaled = drawScaled( image, image.naturalWidth, image.naturalHeight );
			var mask = toMask( scaled.canvas );
			var size = Math.round( Math.max( mask.width, mask.height ) / scaled.scale );

			if ( size < options.minPixels ) {
				throw new ArtworkError( 'lowRes', size );
			}

			return { mask: mask };
		} );
	}

	function fromSvg( file ) {
		return file.text().then( function ( source ) {
			var doc = new DOMParser().parseFromString( source, 'image/svg+xml' );
			var svg = doc.documentElement;

			if ( 'svg' !== svg.nodeName.toLowerCase() || doc.getElementsByTagName( 'parsererror' ).length ) {
				throw new ArtworkError( 'unreadable' );
			}
			if ( svg.getElementsByTagName( 'image' ).length ) {
				throw new ArtworkError( 'svgRaster' );
			}

			var box = ( svg.getAttribute( 'viewBox' ) || '' ).trim().split( /[\s,]+/ ).map( Number );
			var width = 4 === box.length ? box[ 2 ] : parseFloat( svg.getAttribute( 'width' ) );
			var height = 4 === box.length ? box[ 3 ] : parseFloat( svg.getAttribute( 'height' ) );

			if ( ! ( width > 0 && height > 0 ) ) {
				throw new ArtworkError( 'unreadable' );
			}
			if ( 4 !== box.length ) {
				svg.setAttribute( 'viewBox', '0 0 ' + width + ' ' + height );
			}

			// Vectors can be drawn at any size, so rasterise large.
			var scale = WORK_SIZE / Math.max( width, height );
			svg.setAttribute( 'width', width * scale );
			svg.setAttribute( 'height', height * scale );

			var blob = new Blob( [ new XMLSerializer().serializeToString( svg ) ], { type: 'image/svg+xml' } );

			return loadImage( blob ).then( function ( image ) {
				return { mask: toMask( drawScaled( image, width * scale, height * scale ).canvas ) };
			} );
		} );
	}

	function fromPdf( file, options ) {
		var library;

		return import( options.pdfjs + 'pdf.min.mjs' ).then( function ( pdfjs ) {
			library = pdfjs;
			library.GlobalWorkerOptions.workerSrc = options.pdfjs + 'pdf.worker.min.mjs';
			return file.arrayBuffer();
		} ).then( function ( buffer ) {
			return library.getDocument( { data: buffer, isEvalSupported: false } ).promise;
		} ).then( function ( pdf ) {
			return pdf.getPage( 1 ).then( function ( page ) {
				var base = page.getViewport( { scale: 1 } );
				var viewport = page.getViewport( { scale: WORK_SIZE / Math.max( base.width, base.height ) } );
				var canvas = makeCanvas( viewport.width, viewport.height );

				return page.render( { canvasContext: canvas.getContext( '2d' ), viewport: viewport } ).promise.then( function () {
					return { mask: toMask( canvas ), pages: pdf.numPages };
				} );
			} );
		} );
	}

	window.rowdyCrowdArtwork = {
		/**
		 * @param {File}   file    Uploaded file.
		 * @param {Object} options minPixels, maxUploadMb and the pdfjs base URL.
		 * @return {Promise} Resolves with { mask, pages }; rejects with { code, detail }.
		 */
		fromFile: function ( file, options ) {
			var extension = ( file.name.split( '.' ).pop() || '' ).toLowerCase();
			var readers = { png: fromPng, jpg: fromPng, jpeg: fromPng, svg: fromSvg, pdf: fromPdf };

			if ( ! readers[ extension ] ) {
				return Promise.reject( new ArtworkError( 'badType' ) );
			}
			if ( file.size > options.maxUploadMb * 1024 * 1024 ) {
				return Promise.reject( new ArtworkError( 'tooBig', options.maxUploadMb ) );
			}

			return readers[ extension ]( file, options ).catch( function ( error ) {
				throw error instanceof ArtworkError ? error : new ArtworkError( 'unreadable' );
			} );
		},

		/**
		 * @param {string} message Up to three lines.
		 * @param {Object} font    name and weight.
		 * @return {Promise<?HTMLCanvasElement>} Ink mask, or null when there is nothing to draw.
		 */
		fromText: function ( message, font ) {
			var lines = message.split( '\n' ).map( function ( line ) {
				return line.trim();
			} ).filter( Boolean ).slice( 0, 3 );

			if ( ! lines.length ) {
				return Promise.resolve( null );
			}

			var spec = font.weight + ' 200px "' + font.name + '"';

			return document.fonts.load( spec, lines.join( '' ) ).catch( function () {} ).then( function () {
				var context = makeCanvas( 1, 1 ).getContext( '2d' );
				context.font = spec;
				var width = Math.max.apply( null, lines.map( function ( line ) {
					return context.measureText( line ).width;
				} ) );
				var canvas = makeCanvas( width + 200, lines.length * 260 + 120 );
				context = canvas.getContext( '2d' );
				context.font = spec;
				context.textAlign = 'center';
				context.textBaseline = 'middle';
				lines.forEach( function ( line, index ) {
					context.fillText( line, canvas.width / 2, 190 + index * 260 );
				} );

				try {
					return toMask( drawScaled( canvas, canvas.width, canvas.height ).canvas );
				} catch ( error ) {
					return null;
				}
			} );
		}
	};
}() );
