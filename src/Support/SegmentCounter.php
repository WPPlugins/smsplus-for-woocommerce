<?php
/**
 * SMS encoding and segment counts.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Support;

/**
 * Measures text in GSM-7 septets or UTF-16 code units.
 */
final class SegmentCounter {
	/**
	 * GSM 03.38 default alphabet, excluding the reserved escape code.
	 *
	 * @var string
	 */
	private const GSM_BASIC = '@£$¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà' . "\n\r";

	/**
	 * GSM 03.38 extension characters, each prefixed by an escape septet.
	 *
	 * @var string
	 */
	private const GSM_EXTENSION = '^{}\\[~]|€' . "\f";

	/**
	 * Determines the encoding, total units, and segment count for UTF-8 message text.
	 *
	 * @param string $text Message to measure.
	 * @return array{encoding: 'GSM-7'|'UCS-2', length: int, segments: int, perSegmentLimit: int}
	 */
	public static function analyze( string $text ): array {
		$characters = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $characters ) {
			$characters = [];
		}

		$units    = self::gsm_units( $characters );
		$is_gsm   = null !== $units;
		$units    = $units ?? array_map( static fn ( string $character ): int => 4 === strlen( $character ) ? 2 : 1, $characters );
		$length   = array_sum( $units );
		$limit    = $is_gsm ? 160 : 70;
		$segments = empty( $units ) ? 0 : 1;

		if ( $length > $limit ) {
			$limit    = $is_gsm ? 153 : 67;
			$occupied = 0;
			foreach ( $units as $width ) {
				// Keep an escape sequence or UTF-16 surrogate pair in one segment.
				if ( $occupied + $width > $limit ) {
					++$segments;
					$occupied = 0;
				}
				$occupied += $width;
			}
		}

		return [
			'encoding'        => $is_gsm ? 'GSM-7' : 'UCS-2',
			'length'          => $length,
			'segments'        => $segments,
			'perSegmentLimit' => $limit,
		];
	}

	/**
	 * Gets the GSM-7 width of each character.
	 *
	 * @param string[] $characters Message split into UTF-8 characters.
	 * @return list<int>|null Widths, or null when the message requires Unicode.
	 */
	private static function gsm_units( array $characters ): ?array {
		$units = [];
		foreach ( $characters as $character ) {
			if ( str_contains( self::GSM_BASIC, $character ) ) {
				$units[] = 1;
			} elseif ( str_contains( self::GSM_EXTENSION, $character ) ) {
				$units[] = 2;
			} else {
				return null;
			}
		}

		return $units;
	}
}
