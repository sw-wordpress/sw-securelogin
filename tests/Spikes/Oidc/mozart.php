<?php
/** Bounded upstream discovery diagnostic; never a production build or scoping pass. */
declare(strict_types=1);

use CoenJacobs\Mozart\Config\ConfigDefaultsResolver;
use CoenJacobs\Mozart\Config\Package;
use CoenJacobs\Mozart\Exceptions\ConfigurationException;
use CoenJacobs\Mozart\PackageFactory;
use CoenJacobs\Mozart\PackageFinder;

require $argv[2] ?? '/mozart/vendor/autoload.php';

final class OidcMozartCycle extends RuntimeException {
	public function __construct(public readonly array $cycle) {
		parent::__construct('Recursive upstream package discovery.');
	}
}

// Exercise the real finder used by Compose, but stop before re-entering an active
// package. Raw Compose exhausts the PHP stack/memory before the virtual-package
// diagnostic on this lock. This guard observes that failure, not a packaging fix.
$finder = new class extends PackageFinder {
	private array $active = [];

	public function getPackageBySlug(string $slug): ?Package {
		$position = array_search($slug, $this->active, true);
		if ($position !== false) {
			throw new OidcMozartCycle(array_merge(array_slice($this->active, $position), [$slug]));
		}
		$this->active[] = $slug;
		try {
			return parent::getPackageBySlug($slug);
		} finally {
			array_pop($this->active);
		}
	}
};
$project = $argv[1] ?? '/project';
$factory = new PackageFactory();
$root = $factory->createPackage($project . '/composer.json');
$config = $factory->resolveConfig($root);
(new ConfigDefaultsResolver())->apply($config, $root);
$config->setWorkingDir($project);
$finder->setConfig($config);

try {
	$finder->getPackageBySlug('web-token/jwt-library');
	throw new RuntimeException('Upstream cycle behavior changed; review package discovery and scoping.');
} catch (OidcMozartCycle $error) {
	$knownCycles = [
		['web-token/jwt-library', 'web-token/jwt-rsa15', 'web-token/jwt-library'],
		['web-token/jwt-library', 'web-token/jwt-unsecured', 'web-token/jwt-library'],
	];
	if (!in_array($error->cycle, $knownCycles, true)) {
		throw $error;
	}
	echo 'UPSTREAM LIMITATION: recursive PackageFinder cycle: ' . implode(' -> ', $error->cycle) . "\n";
}

try {
	$finder->getPackageBySlug('psr/http-client-implementation');
} catch (ConfigurationException $error) {
	if ("Couldn't load package based on provided slug: psr/http-client-implementation" !== $error->getMessage()) {
		throw $error;
	}
	echo "UPSTREAM LIMITATION: PackageFinder cannot resolve psr/http-client-implementation; the project adapter must handle it.\n";
	exit(0);
}
throw new RuntimeException('Upstream virtual-package behavior changed; review resolution and scoping.');
