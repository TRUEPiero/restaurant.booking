<?php

use Restaurant\Booking\Install\ModuleFiles;

require dirname(__DIR__) . '/install/files.php';

$root = sys_get_temp_dir() . '/rb-install-' . bin2hex(random_bytes(8));
mkdir($root);
$files = new ModuleFiles($root);
$target = $root . '/bitrix/admin/booking_hostess.php';
try {
    $files->install();
    assert(is_file($target));
    $update = new ModuleFiles($root);
    $update->install(dirname(__DIR__));
    assert(is_file($target));
    $update->rollback();
    assert(is_file($root . '/local/components/restaurant/table.booking/templates/.default/template.php'));
    $files->rollback();
    assert(!file_exists($target));
    file_put_contents($target, 'foreign');
    try {
        $files->install();
        throw new LogicException('Conflict was missed');
    } catch (RuntimeException $exception) {
        assert($exception->getMessage() === 'RB_INSTALL_CONFLICT');
    }
    assert(file_get_contents($target) === 'foreign');
    unlink($target);
    $files->install();
    file_put_contents($target, 'custom');
    try {
        $update->install(dirname(__DIR__));
        throw new LogicException('Custom file overwritten');
    } catch (RuntimeException $exception) {
        assert($exception->getMessage() === 'RB_INSTALL_CONFLICT');
    }
    $files->remove();
    assert(file_get_contents($target) === 'custom');
    assert(!is_file($root . '/local/js/truepiero.booking/vue.min.js'));
    unlink($target);
    $files->install();
    $files->remove();
} finally {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
