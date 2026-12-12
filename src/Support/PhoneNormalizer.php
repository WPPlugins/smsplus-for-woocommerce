<?php
/**
 * Phone number normalization.
 *
 * @package Ewa\SmsPlusReminder
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Support;

/**
 * Converts supported dialing formats to E.164 notation.
 */
final class PhoneNormalizer {
	/**
	 * Normalizes a phone number using the default calling code for national notation.
	 *
	 * @param string $raw_phone             Phone number as entered.
	 * @param string $default_country_code Default international calling code with a leading plus.
	 * @return string|null Normalized number, or null for unsupported or malformed input.
	 */
	public static function normalize( string $raw_phone, string $default_country_code = '+359' ): ?string {
		if ( ! preg_match( '/\A\h*\+?(?:[0-9]|\([0-9]+\))(?:\h*(?:-\h*)?(?:[0-9]|\([0-9]+\)))*\h*\z/u', $raw_phone ) ) {
			return null;
		}

		$phone = preg_replace( '/[\h()-]/u', '', $raw_phone ) ?? '';
		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		} elseif ( ! str_starts_with( $phone, '+' ) ) {
			if ( ! preg_match( '/\A\+[1-9][0-9]{0,2}\z/', $default_country_code ) ) {
				return null;
			}

			if ( str_starts_with( $phone, '0' ) ) {
				$phone = $default_country_code . substr( $phone, 1 );
			} elseif ( str_starts_with( $phone, substr( $default_country_code, 1 ) ) ) {
				$phone = '+' . $phone;
			}
		}

		$pattern = str_starts_with( $phone, '+359' ) ? '/\A\+359[1-9][0-9]{6,8}\z/' : '/\A\+[1-9][0-9]{7,14}\z/';

		return preg_match( $pattern, $phone ) ? $phone : null;
	}
}
