<?php
/**
 * Registry of read-only courier providers.
 *
 * @package Ewa\SmsPlusReminder\Courier
 */

declare(strict_types=1);

namespace Ewa\SmsPlusReminder\Courier;

use Ewa\SmsPlusReminder\Courier\Provider\BoxNowProvider;
use Ewa\SmsPlusReminder\Courier\Provider\EcontProvider;
use Ewa\SmsPlusReminder\Courier\Provider\PigeonProvider;
use Ewa\SmsPlusReminder\Courier\Provider\SpeedyProvider;

/** Indexes courier providers by slug and filters active integrations. */
final class CourierRegistry {

	/**
	 * Provider instances keyed by their slugs.
	 *
	 * @var array<string, CourierProviderInterface>
	 */
	private array $providers = [];

	/**
	 * Index providers by their stable slugs.
	 *
	 * @param array<CourierProviderInterface> $providers Providers in lookup priority order.
	 */
	public function __construct( array $providers = [] ) {
		foreach ( $providers as $provider ) {
			$this->providers[ $provider->get_slug() ] = $provider;
		}
	}

	/**
	 * Construct the supported providers using the current plugin settings.
	 *
	 * @param array<string, mixed> $settings Normalized plugin settings.
	 */
	public static function from_settings( array $settings ): self {
		$couriers = (array) ( $settings['couriers'] ?? [] );
		return new self(
			[
				new SpeedyProvider( (array) ( $couriers['speedy'] ?? [] ) ),
				new BoxNowProvider( (array) ( $couriers['boxnow'] ?? [] ) ),
				new EcontProvider( (array) ( $couriers['econt'] ?? [] ) ),
				new PigeonProvider( (array) ( $couriers['pigeon'] ?? [] ) ),
			]
		);
	}

	/**
	 * Return configured providers in lookup priority order.
	 *
	 * @return list<CourierProviderInterface>
	 */
	public function get_configured_providers(): array {
		return array_values(
			array_filter(
				$this->providers,
				static fn ( CourierProviderInterface $provider ): bool => $provider->is_configured()
			)
		);
	}

	/**
	 * Get a registered provider by its stable slug.
	 *
	 * @param string $slug Stable courier slug.
	 */
	public function get_provider( string $slug ): ?CourierProviderInterface {
		return $this->providers[ $slug ] ?? null;
	}
}
