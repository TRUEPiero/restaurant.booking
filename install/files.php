<?php

namespace Restaurant\Booking\Install;

use RuntimeException;

final class ModuleFiles
{
    private array $sources = [];
    private array $created = [];
    private array $replaced = [];

    public function __construct(private string $root)
    {
        $paths = [
            __DIR__ . '/admin' => '/bitrix/admin',
            __DIR__ . '/components/table.booking' => '/local/components/restaurant/table.booking',
            dirname(__DIR__) . '/include/js' => '/local/js/truepiero.booking',
            dirname(__DIR__) . '/include/css' => '/local/css/truepiero.booking',
        ];
        foreach ($paths as $source => $target) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    throw new RuntimeException('RB_INSTALL_FILES');
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($source)));
                $this->sources[$target . $relative] = $file->getPathname();
            }
        }
    }

    private function path(string $relative): string
    {
        $path = $this->root;
        foreach (explode('/', ltrim($relative, '/')) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new RuntimeException('RB_INSTALL_CONFLICT');
            }
        }
        return $path;
    }

    public function check(?string $previousModule = null): void
    {
        foreach ($this->sources as $relative => $source) {
            $target = $this->path($relative);
            if (file_exists($target)) {
                $previous = $previousModule . substr($source, strlen(dirname(__DIR__)));
                if (!$previousModule || !is_file($target) || !is_file($previous) || is_link($previous)
                    || !hash_file('sha256', $previous)
                    || hash_file('sha256', $previous) !== hash_file('sha256', $target)) {
                    throw new RuntimeException('RB_INSTALL_CONFLICT');
                }
            }
        }
    }

    public function install(?string $previousModule = null): void
    {
        $this->created = [];
        $this->replaced = [];
        $this->check($previousModule);
        foreach ($this->sources as $relative => $source) {
            $target = $this->path($relative);
            $dir = dirname($target);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
            if ($previousModule && is_file($target)) {
                $previous = $previousModule . substr($source, strlen(dirname(__DIR__)));
                $old = file_get_contents($target);
                $new = file_get_contents($source);
                if ($old === false || $new === false || $old !== file_get_contents($previous)) {
                    throw new RuntimeException('RB_INSTALL_CONFLICT');
                }
                if ($old !== $new) {
                    $this->replaced[$target] = $old;
                    if (file_put_contents($target, $new, LOCK_EX) !== strlen($new)) {
                        throw new RuntimeException('RB_INSTALL_FILES');
                    }
                }
                continue;
            }
            $handle = fopen($target, 'xb');
            if (!$handle) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
            $this->created[] = $target;
            try {
                $data = file_get_contents($source);
                if ($data === false || fwrite($handle, $data) !== strlen($data)) {
                    throw new RuntimeException('RB_INSTALL_FILES');
                }
            } finally {
                fclose($handle);
            }
        }
    }

    public function rollback(): void
    {
        foreach ($this->replaced as $target => $old) {
            if (is_link($target) || file_put_contents($target, $old, LOCK_EX) !== strlen($old)) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
        }
        $this->replaced = [];
        foreach ($this->created as $target) {
            if (is_file($target) && !unlink($target)) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
        }
        $this->created = [];
    }

    public function remove(): void
    {
        foreach ($this->sources as $relative => $source) {
            $target = $this->path($relative);
            if (!is_file($target)) {
                continue;
            }
            $digest = hash_file('sha256', $source);
            if ($digest && $digest === hash_file('sha256', $target) && !unlink($target)) {
                throw new RuntimeException('RB_INSTALL_FILES');
            }
        }
    }
}
