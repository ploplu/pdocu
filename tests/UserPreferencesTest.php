<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Auth\User;
use Pdocu\Auth\UserPreferences;
use PHPUnit\Framework\TestCase;

final class UserPreferencesTest extends TestCase
{
    use TempDirTrait;

    public function testPerIdentity(): void
    {
        $file = $this->makeTmp() . '/auth/preferences.json';
        $p = new UserPreferences($file);
        $local = new User('jdoe', '', 'jdoe', 'local');
        $windows = new User('jdoe', 'CORP', 'CORP\\jdoe', 'server');
        $anon = User::anonymous();

        $p->set($local, ['theme' => 'book']);
        $p->set($windows, ['theme' => 'midnight']);
        $p->set($anon, ['theme' => 'compact']);

        $again = new UserPreferences($file);
        self::assertSame('book', $again->get($local, 'theme'));
        self::assertSame('midnight', $again->get($windows, 'theme'), 'directory user with the same name is someone else');
        self::assertSame('', $again->get($anon, 'theme'), 'nothing stored for anonymous visitors');
        self::assertSame('dir:corp\\jdoe', UserPreferences::key($windows));

        $again->set($local, ['theme' => '', 'unknown' => 'x']);
        self::assertSame([], (new UserPreferences($file))->for($local), 'empty value removes, unknown keys ignored');

        $again->set($local, ['scheme' => 'dark']);
        $again->set($local, ['theme' => 'book']);
        self::assertSame(['scheme' => 'dark', 'theme' => 'book'], (new UserPreferences($file))->for($local), 'setting one key keeps the others');

        $again->forgetLocal('jdoe');
        self::assertSame('', (new UserPreferences($file))->get($local, 'theme'));
        self::assertSame('midnight', (new UserPreferences($file))->get($windows, 'theme'));
    }
}
