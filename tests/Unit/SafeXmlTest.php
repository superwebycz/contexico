<?php

namespace Tests\Unit;

use App\Enums\ExtractionError;
use App\Extraction\ExtractionException;
use App\Extraction\SafeXml;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsPackages;

/**
 * The only XML reader of the packages (milestone 27, T5): no DOCTYPE (except a plain one when allowed), no entities,
 * the cap, the root, the visit protocol (names, skip, mute, stop) and the libxml state, without any PHP warning.
 */
#[Group('extraction-binaries')]
class SafeXmlTest extends TestCase
{
    use BuildsPackages;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
        set_error_handler(function (int $level, string $message): bool {
            $this->warnings[] = $message;

            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        $this->assertSame([], $this->warnings, 'No PHP warning.');
        parent::tearDown();
    }

    public function test_nodes_are_visited_with_an_end_for_empty_elements_and_text_of_every_kind(): void
    {
        $events = $this->events('<?xml version="1.0"?><!-- c --><r xmlns="urn:a" xmlns:b="urn:b"><e/><b:f>t<![CDATA[<x>]]> <?pi x?></b:f>'."\n".'</r>');

        $this->assertSame(['+r', '+e', '-e', '+f', 'text t', 'text <x>', 'text  ', '-f', 'text '."\n", '-r'], $events);
        $this->assertTrue(SafeXml::available());
    }

    public function test_names_filter_elements_but_not_the_root_or_text(): void
    {
        $this->assertSame(['+r', '+keep', 'text a', '-keep', 'text b'], $this->events('<r><keep>a</keep><drop>b</drop></r>', ['keep' => true]));
    }

    public function test_skip_mute_and_stop(): void
    {
        $xml = '<r><s><x>skipped</x></s><s/><m><x>muted</x></m><m/><after>text</after><stop/><never/></r>';
        $events = [];
        $bytes = SafeXml::read($this->source($xml), 1000, function (SafeXml $node) use (&$events): int {
            $events[] = $this->event($node);

            return match (true) {
                $node->type === SafeXml::ELEMENT && $node->name === 's' => SafeXml::SKIP,
                $node->type === SafeXml::ELEMENT && $node->name === 'm' => SafeXml::MUTE,
                $node->type === SafeXml::END && $node->name === 'stop' => SafeXml::STOP,
                default => SafeXml::NEXT,
            };
        });

        $this->assertNull($bytes, 'Stopped before the end.');
        $this->assertSame(['+r', '+s', '+s', '+m', '-m', '+m', '-m', '+after', 'text text', '-after', '+stop', '-stop'], $events);
        $this->assertNull(SafeXml::read($this->source('<r>text</r>'), 1000, fn (SafeXml $node) => $node->type === SafeXml::TEXT ? SafeXml::STOP : SafeXml::NEXT));
        $this->assertNull(SafeXml::read($this->source('<r/>'), 1000, fn (SafeXml $node) => $node->type === SafeXml::END ? SafeXml::STOP : SafeXml::NEXT));
    }

    public function test_the_whole_source_is_counted_also_after_the_root(): void
    {
        $xml = '<r><a/></r>'.str_repeat("\n", 100).'<!-- end -->';

        $this->assertSame(strlen($xml), SafeXml::read($this->source($xml), strlen($xml), fn () => SafeXml::NEXT));
        $this->expectErrorCode(ExtractionError::TooLarge, fn () => SafeXml::read($this->source($xml), strlen($xml) - 1, fn () => SafeXml::NEXT));
        $this->expectErrorCode(ExtractionError::TooLarge, fn () => SafeXml::read($this->source('<r>'.str_repeat('<a/>', 5000).'</r>'), 100, fn () => SafeXml::NEXT));
    }

    public function test_attributes_with_and_without_namespace(): void
    {
        $seen = [];
        SafeXml::read($this->source('<r xmlns:a="urn:a" xmlns:b="urn:b" plain="1" a:x="2" b:x="3"/>'), 1000, function (SafeXml $node) use (&$seen): int {
            if ($node->type === SafeXml::ELEMENT) {
                $seen = [$node->attribute('plain'), $node->attribute('x', 'urn:a', 'urn:b'), $node->attribute('x', 'urn:c', 'urn:b'), $node->attribute('x', 'urn:c'), $node->attribute('missing')];
            }

            return SafeXml::NEXT;
        });

        $this->assertSame(['1', '2', '3', null, null], $seen);
    }

    public function test_the_root_must_be_the_expected_element(): void
    {
        $this->assertSame(strlen('<a:r xmlns:a="u"/>'), SafeXml::read($this->source('<a:r xmlns:a="u"/>'), 100, fn () => SafeXml::NEXT, ['x' => true], ['r', ['v', 'u']]));
        $this->expectErrorCode(ExtractionError::CorruptFile, fn () => SafeXml::read($this->source('<root/>'), 100, fn () => SafeXml::NEXT, ['x' => true], ['r', ['u']]));
        $this->expectErrorCode(ExtractionError::CorruptFile, fn () => SafeXml::read($this->source('<r xmlns="other"/>'), 100, fn () => SafeXml::NEXT, null, ['r', ['u']]));
    }

    public function test_a_doctype_or_an_entity_is_corrupt_except_a_plain_doctype_when_allowed(): void
    {
        $plain = '<!DOCTYPE manifest:manifest PUBLIC "-//OpenOffice.org//DTD Manifest 1.0//EN" "Manifest.dtd"><manifest:manifest xmlns:manifest="urn:m"/>';
        $leak = 'file://'.__FILE__;

        $this->assertSame(strlen($plain), SafeXml::read($this->source($plain), 1000, fn () => SafeXml::NEXT, null, null, true));
        foreach ([
            [$plain, false],
            ['<!DOCTYPE r [ <!ENTITY x "y"> ]><r>&x;</r>', true],
            ['<!DOCTYPE r [<!ELEMENT r ANY>]><r/>', true],
            ['<!DOCTYPE r SYSTEM "x.dtd" [<!ENTITY leak SYSTEM "'.$leak.'">]><r>&leak;</r>', true],
            ['<!DOCTYPE r SYSTEM "missing.dtd"><r>&undeclared;</r>', true],
            ['<!DOCTYPE r PUBLIC "x" "y" <!ENTITY z "z">><r/>', true],
            ['<r>&undeclared;</r>', false],
        ] as [$xml, $allowed]) {
            $this->expectErrorCode(ExtractionError::CorruptFile, fn () => SafeXml::read($this->source($xml), 100000, fn () => SafeXml::NEXT, null, null, $allowed));
        }
    }

    public function test_invalid_xml_is_corrupt_and_the_libxml_state_is_kept(): void
    {
        foreach ([true, false] as $internal) {
            libxml_use_internal_errors($internal);
            foreach (['<r><a></r>', '', "\xFF\xFE", '<r/><r/>', '<r>'] as $xml) {
                $this->expectErrorCode(ExtractionError::CorruptFile, fn () => SafeXml::read($this->source($xml), 1000, fn () => SafeXml::NEXT));
                $this->assertSame($internal, libxml_use_internal_errors($internal));
                $this->assertSame([], libxml_get_errors());
            }
        }
        libxml_use_internal_errors(false);
    }

    public function test_a_failing_visitor_leaves_nothing_behind(): void
    {
        $source = $this->source('<r><a/></r>');

        try {
            SafeXml::read($source, 1000, fn () => throw new ExtractionException(ExtractionError::PasswordProtected));
            $this->fail('Expected password_protected');
        } catch (ExtractionException $e) {
            $this->assertSame(ExtractionError::PasswordProtected, $e->error);
        }
        $this->assertFalse(is_resource($source), 'The source is closed.');
        $this->assertFalse(libxml_use_internal_errors(false));
    }

    /**
     * Visited nodes as +name, -name and text … for $xml.
     *
     * @param  array<string, true>|null  $names
     * @return list<string>
     */
    private function events(string $xml, ?array $names = null): array
    {
        $events = [];
        $this->assertSame(strlen($xml), SafeXml::read($this->source($xml), strlen($xml), function (SafeXml $node) use (&$events): int {
            $events[] = $this->event($node);

            return SafeXml::NEXT;
        }, $names));

        return $events;
    }

    private function event(SafeXml $node): string
    {
        return match ($node->type) {
            SafeXml::ELEMENT => '+'.$node->name,
            SafeXml::END => '-'.$node->name,
            default => 'text '.$node->text(),
        };
    }

    private function expectErrorCode(ExtractionError $error, callable $call): void
    {
        try {
            $call();
            $this->fail("Expected {$error->value}");
        } catch (ExtractionException $e) {
            $this->assertSame($error, $e->error);
        }
    }

    /**
     * @return resource
     */
    private function source(string $content)
    {
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
