<?php
/**
 * Compile every .po in languages/ to the .mo WordPress actually reads.
 *
 * The .po files are the source a translator edits; the .mo is what
 * `load_plugin_textdomain()` loads at runtime, and a stale one is invisible —
 * the screen simply shows English again. Run this after touching a .po:
 *
 *     php tools/make-mo.php
 *
 * Written in PHP rather than calling msgfmt because PHP is the one runtime
 * everyone working on this plugin already has, and gettext's command-line tools
 * are not installed on Windows by default.
 *
 * It refuses to write a catalogue whose printf placeholders do not match the
 * English: a translation that loses %s makes sprintf emit the wrong text at
 * runtime, and losing one of %1$s/%2$s silently drops a number from a message
 * about money.
 *
 * @package Polako Gateway for WooCommerce
 */

declare( strict_types = 1 );

/**
 * Read a .po into an id => string map.
 *
 * @param string $path File to read.
 * @return array<string,string>
 */
function polako_parse_po( string $path ): array {
	$entries = array();
	$id      = null;
	$target  = null;
	$buffer  = array(
		'id'  => '',
		'str' => '',
	);

	$flush = static function () use ( &$entries, &$buffer, &$id ) {
		if ( null !== $id ) {
			$entries[ $buffer['id'] ] = $buffer['str'];
		}
	};

	foreach ( file( $path, FILE_IGNORE_NEW_LINES ) as $line ) {
		$line = trim( $line );

		if ( '' === $line || '#' === substr( $line, 0, 1 ) ) {
			continue;
		}

		if ( 0 === strpos( $line, 'msgid ' ) ) {
			$flush();
			$id     = true;
			$buffer = array(
				'id'  => polako_po_unquote( substr( $line, 6 ) ),
				'str' => '',
			);
			$target = 'id';
			continue;
		}

		if ( 0 === strpos( $line, 'msgstr ' ) ) {
			$buffer['str'] = polako_po_unquote( substr( $line, 7 ) );
			$target        = 'str';
			continue;
		}

		if ( '"' === substr( $line, 0, 1 ) && null !== $target ) {
			$buffer[ $target ] .= polako_po_unquote( $line );
		}
	}

	$flush();

	return $entries;
}

/**
 * Turn one quoted .po fragment into its text.
 *
 * @param string $quoted Fragment including its surrounding quotes.
 * @return string
 */
function polako_po_unquote( string $quoted ): string {
	$quoted = trim( $quoted );
	if ( '"' === substr( $quoted, 0, 1 ) ) {
		$quoted = substr( $quoted, 1, -1 );
	}

	return str_replace(
		array( '\\n', '\\t', '\\"', '\\\\' ),
		array( "\n", "\t", '"', '\\' ),
		$quoted
	);
}

/**
 * Write the binary catalogue.
 *
 * Keys have to be sorted: gettext binary-searches the id table and a catalogue
 * out of order looks half-translated rather than broken.
 *
 * @param string               $path    Destination .mo.
 * @param array<string,string> $entries Catalogue, including the "" header.
 * @return void
 */
function polako_write_mo( string $path, array $entries ): void {
	ksort( $entries, SORT_STRING );

	$ids   = implode( "\0", array_keys( $entries ) );
	$strs  = implode( "\0", array_values( $entries ) );
	$count = count( $entries );

	$ids_start  = 7 * 4 + 16 * $count;
	$strs_start = $ids_start + strlen( $ids ) + 1;

	$id_table  = '';
	$str_table = '';
	$offset    = 0;
	foreach ( array_keys( $entries ) as $key ) {
		$id_table .= pack( 'VV', strlen( $key ), $ids_start + $offset );
		$offset   += strlen( $key ) + 1;
	}
	$offset = 0;
	foreach ( $entries as $value ) {
		$str_table .= pack( 'VV', strlen( $value ), $strs_start + $offset );
		$offset    += strlen( $value ) + 1;
	}

	file_put_contents(
		$path,
		pack( 'VVVVVVV', 0x950412de, 0, $count, 7 * 4, 7 * 4 + 8 * $count, 0, 0 )
		. $id_table . $str_table
		. $ids . "\0" . $strs . "\0"
	);
}

$languages = __DIR__ . '/../languages';
$failures  = 0;

foreach ( glob( $languages . '/*.po' ) as $po ) {
	$entries = polako_parse_po( $po );
	$locale  = basename( $po, '.po' );

	foreach ( $entries as $msgid => $msgstr ) {
		if ( '' === $msgid ) {
			continue;
		}

		if ( '' === $msgstr ) {
			printf( "%s: untranslated: %s\n", $locale, $msgid );
			++$failures;
			continue;
		}

		preg_match_all( '/%(?:\d+\$)?[sd]|%%/', $msgid, $want );
		preg_match_all( '/%(?:\d+\$)?[sd]|%%/', $msgstr, $got );
		sort( $want[0] );
		sort( $got[0] );
		if ( $want[0] !== $got[0] ) {
			printf(
				"%s: placeholders [%s] != [%s] in: %s\n",
				$locale,
				implode( ' ', $got[0] ),
				implode( ' ', $want[0] ),
				substr( $msgid, 0, 60 )
			);
			++$failures;
		}
	}

	if ( $failures > 0 ) {
		continue;
	}

	polako_write_mo( $languages . '/' . $locale . '.mo', $entries );
	printf( "%s: %d strings\n", $locale, count( $entries ) - 1 );
}

exit( $failures > 0 ? 1 : 0 );
