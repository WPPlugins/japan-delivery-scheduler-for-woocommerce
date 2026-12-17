<?php
/**
 * Holiday CSV parser.
 *
 * @package JapanDeliveryScheduler
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads a holiday CSV such as the Cabinet Office's syukujitsu.csv.
 *
 * Accepts Shift_JIS (CP932) or UTF-8 with or without BOM; column 1 is the date
 * (Y/n/j, Y/m/d or Y-m-d), column 2 the optional name. A first line without a
 * date is treated as a header. Nothing is stored: the caller decides what to keep.
 */
class JPDS_CSV_Parser {

	/**
	 * Maximum number of error lines reported back.
	 */
	const MAX_ERRORS = 20;

	/**
	 * Parses CSV content.
	 *
	 * @param string $content Raw file content.
	 * @param string $today   Today in Y-m-d; earlier dates are skipped.
	 * @return array{holidays:array<string,string>,skipped_past:int,errors:array<int,array{line:int,text:string}>}|WP_Error
	 */
	public function parse( $content, $today ) {
		$content = $this->to_utf8( (string) $content );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$holidays     = array();
		$skipped_past = 0;
		$errors       = array();
		$seen_data    = false;

		$lines = preg_split( '/\r\n|\r|\n/', $content );
		foreach ( $lines as $index => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cells = str_getcsv( $line, ',', '"', '\\' );
			$date  = $this->normalize_date( isset( $cells[0] ) ? trim( $cells[0] ) : '' );

			if ( null === $date ) {
				if ( $seen_data ) {
					if ( count( $errors ) < self::MAX_ERRORS ) {
						$errors[] = array(
							'line' => $index + 1,
							'text' => mb_substr( sanitize_text_field( $line ), 0, 100 ),
						);
					}
				}
				// The first non-empty line without a date is the header.
				$seen_data = true;
				continue;
			}
			$seen_data = true;

			if ( $date < $today ) {
				++$skipped_past;
				continue;
			}
			$name              = isset( $cells[1] ) ? sanitize_text_field( $cells[1] ) : '';
			$holidays[ $date ] = mb_substr( $name, 0, JPDS_Settings::MAX_LABEL_LENGTH );
		}

		ksort( $holidays );

		return array(
			'holidays'     => $holidays,
			'skipped_past' => $skipped_past,
			'errors'       => $errors,
		);
	}

	/**
	 * Normalizes Y/n/j, Y/m/d or Y-m-d to Y-m-d.
	 *
	 * @param string $value Raw cell.
	 * @return string|null Null when not a real date.
	 */
	public function normalize_date( $value ) {
		if ( ! preg_match( '#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $value, $m ) ) {
			return null;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] );
	}

	/**
	 * Strips a UTF-8 BOM and converts Shift_JIS (CP932) to UTF-8.
	 *
	 * @param string $content Raw content.
	 * @return string|WP_Error
	 */
	private function to_utf8( $content ) {
		if ( 0 === strncmp( $content, "\xEF\xBB\xBF", 3 ) ) {
			$content = substr( $content, 3 );
		}
		if ( $this->is_utf8( $content ) ) {
			return $content;
		}

		$unreadable = new WP_Error( 'jpds_csv_encoding', __( 'The file could not be read. Save it as UTF-8 or Shift_JIS CSV and try again.', 'japan-delivery-scheduler' ) );

		$converted = false;
		if ( function_exists( 'mb_convert_encoding' ) ) {
			// mb_convert_encoding() silently replaces invalid bytes, so check first.
			if ( ! mb_check_encoding( $content, 'SJIS-win' ) ) {
				return $unreadable;
			}
			$converted = mb_convert_encoding( $content, 'UTF-8', 'SJIS-win' );
		} elseif ( function_exists( 'iconv' ) ) {
			$converted = iconv( 'CP932', 'UTF-8//IGNORE', $content );
			if ( '' === $converted && '' !== $content ) {
				return $unreadable;
			}
		} else {
			return new WP_Error( 'jpds_csv_encoding', __( 'This server cannot convert Shift_JIS files (the PHP mbstring and iconv extensions are both missing). Save the CSV as UTF-8 and try again.', 'japan-delivery-scheduler' ) );
		}

		if ( ! is_string( $converted ) || ! $this->is_utf8( $converted ) ) {
			return $unreadable;
		}
		return $converted;
	}

	/**
	 * Whether a string is valid UTF-8.
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	private function is_utf8( $content ) {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( $content, 'UTF-8' );
		}
		return 1 === preg_match( '//u', $content );
	}
}
