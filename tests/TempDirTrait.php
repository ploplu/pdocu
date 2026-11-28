<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Util\AtomicFile;

trait TempDirTrait
{
    private string $tmp;

    protected function makeTmp(): string
    {
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdocu-test-' . bin2hex(random_bytes(4));
        AtomicFile::ensureDir($this->tmp);
        return $this->tmp;
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp)) {
            AtomicFile::removeTree($this->tmp);
        }
    }
}
