<?php

namespace Tests\Unit;

use App\Inbox\ArchiveNamer;
use App\Inbox\InboxMover;
use App\Inbox\InboxScanner;
use App\Inbox\LocalInboxFilesystem;
use App\Inbox\MoveFailed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class InboxArchiveTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/archive-'.getmypid().'-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir.'/target');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_archive_directory_has_a_two_digit_month_and_optional_day(): void
    {
        config(['contexico.inbox.archive_depth' => 'month']);
        $this->assertSame('2026/01', ArchiveNamer::directory(Carbon::parse('2026-01-05 10:00:00')));
        config(['contexico.inbox.archive_depth' => 'day']);
        $this->assertSame('2026/01/05', ArchiveNamer::directory(Carbon::parse('2026-01-05 10:00:00')));
    }

    public function test_archive_name_has_the_time_eight_random_characters_and_the_cleaned_name(): void
    {
        $name = ArchiveNamer::fileName(Carbon::parse('2026-10-05 14:30:12'), 'faktura-122.pdf');

        $this->assertMatchesRegularExpression('/^20261005T143012_[a-z0-9]{8}_faktura-122\.pdf$/', $name);
        $this->assertNotSame($name, ArchiveNamer::fileName(Carbon::parse('2026-10-05 14:30:12'), 'faktura-122.pdf'));
    }

    public function test_cleaning_removes_separators_and_control_characters_and_keeps_the_extension(): void
    {
        $this->assertSame('etcpasswd.pdf', ArchiveNamer::clean('../etc/passwd.pdf'));
        $this->assertSame('ab.txt', ArchiveNamer::clean("a\x00\x1F\x7Fb.txt"));
        $this->assertSame('ab.txt', ArchiveNamer::clean('a\\b.txt'));
        $this->assertSame('file', ArchiveNamer::clean(" . \t"));
        $long = ArchiveNamer::clean(str_repeat('ž', 300).'.docx');
        $this->assertSame(100, mb_strlen($long));
        $this->assertStringEndsWith('.docx', $long);
        $this->assertTrue(mb_check_encoding(ArchiveNamer::clean("a\xff.txt"), 'UTF-8'));
    }

    public function test_mover_never_overwrites_and_takes_a_new_name_on_a_collision(): void
    {
        file_put_contents($this->dir.'/zdroj.txt', 'nový');
        file_put_contents($this->dir.'/target/obsazeno.txt', 'původní');
        $names = ['obsazeno.txt', 'volno.txt'];

        $final = (new InboxMover(new LocalInboxFilesystem))->move($this->dir.'/zdroj.txt', $this->dir.'/target', function () use (&$names): string {
            return (string) array_shift($names);
        });

        $this->assertSame('volno.txt', $final);
        $this->assertSame('původní', file_get_contents($this->dir.'/target/obsazeno.txt'));
        $this->assertSame('nový', file_get_contents($this->dir.'/target/volno.txt'));
        $this->assertFileDoesNotExist($this->dir.'/zdroj.txt');
    }

    public function test_mover_gives_up_when_every_name_collides_and_keeps_the_source(): void
    {
        file_put_contents($this->dir.'/zdroj.txt', 'nový');
        file_put_contents($this->dir.'/target/obsazeno.txt', 'původní');

        try {
            (new InboxMover(new LocalInboxFilesystem))->move($this->dir.'/zdroj.txt', $this->dir.'/target', fn () => 'obsazeno.txt');
            $this->fail('Expected MoveFailed');
        } catch (MoveFailed) {
            $this->assertFileExists($this->dir.'/zdroj.txt');
            $this->assertSame('původní', file_get_contents($this->dir.'/target/obsazeno.txt'));
        }
    }

    public function test_mover_refuses_links_and_missing_sources(): void
    {
        symlink('/etc/hostname', $this->dir.'/odkaz.txt');

        foreach (['odkaz.txt', 'neexistuje.txt'] as $name) {
            try {
                (new InboxMover(new LocalInboxFilesystem))->move($this->dir.'/'.$name, $this->dir.'/target', fn () => 'x.txt');
                $this->fail("Expected MoveFailed for $name");
            } catch (MoveFailed) {
                $this->assertFileDoesNotExist($this->dir.'/target/x.txt');
            }
        }
        $this->assertTrue(is_link($this->dir.'/odkaz.txt'));
    }

    public function test_local_copy_never_overwrites_an_existing_target(): void
    {
        file_put_contents($this->dir.'/a.txt', 'a');
        file_put_contents($this->dir.'/b.txt', 'b');

        $this->assertFalse((new LocalInboxFilesystem)->copy($this->dir.'/a.txt', $this->dir.'/b.txt'));
        $this->assertSame('b', file_get_contents($this->dir.'/b.txt'));
        $this->assertFalse((new LocalInboxFilesystem)->rename($this->dir.'/a.txt', $this->dir.'/b.txt'));
        $this->assertSame('b', file_get_contents($this->dir.'/b.txt'));
    }

    public function test_ignored_names(): void
    {
        foreach (['.hidden', '~$doc.docx', 'a.tmp', 'a.PART', 'a.crdownload', 'Thumbs.db', 'DESKTOP.INI', '.DS_Store'] as $name) {
            $this->assertTrue(InboxScanner::ignored($name), $name);
        }
        foreach (['faktura.pdf', 'tmp.pdf', 'part.txt', 'a~$.pdf'] as $name) {
            $this->assertFalse(InboxScanner::ignored($name), $name);
        }
    }
}
