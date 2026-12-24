<?php
declare(strict_types=1);

namespace KramKit\AiAssistant\Model;

use Composer\InstalledVersions;
use KramKit\AiAssistant\Api\CentralInterface;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Framework\Module\ModuleListInterface;
use OutOfBoundsException;

class OfflineCentral implements CentralInterface
{
    public function __construct(
        private readonly ModuleListInterface $modules,
        private readonly ComponentRegistrarInterface $registrar
    ) {
    }

    public function connected(): bool
    {
        return false;
    }

    public function request(string $operation, array $payload = []): array
    {
        return ['status' => 'offline', 'data' => []];
    }

    public function catalog(): array
    {
        return [
            'version' => null,
            'updated_at' => null,
            'products' => [],
            'documents' => [],
            'services' => [],
            'providers' => [],
            'routing' => [],
            'instructions' => [],
            'recommendations' => [],
            'messages' => [],
        ];
    }

    public function sync(): array
    {
        return ['status' => 'offline', 'version' => null];
    }

    public function inventory(): array
    {
        $inventory = [];
        foreach ($this->modules->getNames() as $module) {
            if (preg_match('/^KramKit_[A-Za-z0-9]+$/D', $module) !== 1) {
                continue;
            }

            $path = $this->registrar->getPath(ComponentRegistrar::MODULE, $module);
            $inventory[$module] = $path === null ? null : $this->version($path);
        }
        ksort($inventory);

        return $inventory;
    }

    private function version(string $path): ?string
    {
        $manifest = $this->read($path . '/composer.json', 65536);
        $metadata = $manifest === null ? null : json_decode($manifest, true);
        $package = $metadata['name'] ?? null;
        if (!is_string($package) || !str_starts_with($package, 'kramkit/module-')) {
            return null;
        }

        if (InstalledVersions::isInstalled($package)) {
            try {
                $installed = InstalledVersions::getInstallPath($package);
                if ($installed !== null && realpath($installed) === realpath($path)) {
                    $version = $this->releaseVersion(InstalledVersions::getPrettyVersion($package));
                    if ($version !== null) {
                        return $version;
                    }
                }
            } catch (OutOfBoundsException) {
                // The registered module may have been installed manually.
            }
        }

        $declared = $metadata['version'] ?? null;
        return $this->releaseVersion($this->read($path . '/VERSION', 128))
            ?? $this->releaseVersion(is_string($declared) ? $declared : null);
    }

    private function releaseVersion(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/^v?(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.+-]+)?)$/D', trim($value), $matches) !== 1) {
            return null;
        }
        return $matches[1];
    }

    private function read(string $path, int $limit): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $contents = file_get_contents($path, false, null, 0, $limit + 1);
        return is_string($contents) && strlen($contents) <= $limit ? $contents : null;
    }
}
