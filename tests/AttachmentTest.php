<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\Descriptor;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\MediaStore;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

final class AttachmentTest extends TestCase
{
    use TempDirTrait;

    private function upload(string $name, string $data): UploadedFile
    {
        $stream = (new StreamFactory())->createStream($data);
        return new UploadedFile($stream, $name, null, strlen($data), UPLOAD_ERR_OK);
    }

    private function store(?array $types = null, int $max = 1024 * 1024): MediaStore
    {
        $repo = new PageRepository($this->makeTmp() . '/content');
        return new MediaStore($repo, 1024 * 1024, false, $max, $types);
    }

    public function testStoresWithReadableNamesAndReusesSameFile(): void
    {
        $m = $this->store();
        $a = $m->storeAttachment('', $this->upload('Network Plan (v2).pdf', "%PDF-1.4\n1"));
        self::assertSame('network-plan-v2.pdf', $a['file']);
        self::assertSame('Network Plan (v2).pdf', $a['name'], 'the original name is kept for display');
        self::assertSame(10, $a['size']);

        $again = $m->storeAttachment('', $this->upload('network plan (v2).pdf', "%PDF-1.4\n1"));
        self::assertSame('network-plan-v2.pdf', $again['file'], 'identical content is reused');
        $other = $m->storeAttachment('', $this->upload('Network Plan (v2).pdf', "%PDF-1.4\n2"));
        self::assertSame('network-plan-v2-2.pdf', $other['file'], 'different content with the same name is not overwritten');
        self::assertNotNull($m->fileIn('', 'network-plan-v2-2.pdf'));
    }

    public function testRefusesDangerousFiles(): void
    {
        $m = $this->store();
        foreach (['tool.exe' => "MZ\x90\x00", 'page.html' => '<html><body>x', 'run.php' => '<?php echo 1;', 'x.svg' => '<svg/>', 'noext' => 'abc'] as $name => $data) {
            try {
                $m->storeAttachment('', $this->upload($name, $data));
                self::fail("$name must be refused");
            } catch (\RuntimeException) {
                self::assertTrue(true);
            }
        }
        // a text file that is really HTML is refused by its content
        $this->expectException(\RuntimeException::class);
        $m->storeAttachment('', $this->upload('notes.txt', "<!DOCTYPE html><html><head><script>alert(1)</script></head></html>"));
    }

    public function testConfiguredTypesCannotUnblock(): void
    {
        $m = $this->store(['pdf', 'exe', '.PHP', 'dwg']);
        self::assertSame(['pdf', 'dwg'], $m->attachmentTypes());
        self::assertFalse($this->store([])->attachmentsEnabled(), 'an empty list switches attachments off');
        $this->expectException(InvalidPathException::class);
        PathGuard::assertMediaFile('evil.php');
    }

    public function testSizeLimit(): void
    {
        $m = $this->store(null, 100);
        $this->expectExceptionMessage('too large');
        $m->storeAttachment('', $this->upload('big.txt', str_repeat('a', 101)));
    }

    public function testDescriptorRoundTrip(): void
    {
        $d = new Descriptor();
        $d->title = 'Plan';
        $d->attachments = [
            ['file' => 'network-plan.pdf', 'name' => 'Network plan <v2> & "final".pdf', 'size' => 1234, 'by' => 'jdoe', 'at' => '2026-11-28T10:00:00Z'],
            ['file' => 'budget.xlsx', 'name' => 'Budget 2027.xlsx', 'size' => 99, 'by' => 'CORP\\anna', 'at' => '2026-11-28T11:00:00Z'],
        ];
        $back = Descriptor::fromXml($d->toXml());
        self::assertSame($d->attachments, $back->attachments);
        self::assertStringContainsString('Budget 2027.xlsx', $back->attachmentText());
        self::assertSame([], Descriptor::fromXml((new Descriptor())->toXml())->attachments);
        self::assertStringNotContainsString('<attachments', (new Descriptor())->toXml(), 'no empty element in old-style descriptors');
    }

    public function testDescriptorStaysReadableWithBrokenInput(): void
    {
        $d = new Descriptor();
        $d->title = "Bad \x01 title";
        // "Übersicht" in Windows-1252 (not valid UTF-8) and a stray control character
        $d->attachments = [['file' => 'a.pdf', 'name' => "Netzwerkplan \xDCbersicht\x02.pdf", 'size' => 1, 'by' => 'x', 'at' => '']];
        $back = Descriptor::fromXml($d->toXml());
        self::assertSame('Bad  title', $back->title);
        self::assertSame('Netzwerkplan Übersicht.pdf', $back->attachments[0]['name']);
    }
}
