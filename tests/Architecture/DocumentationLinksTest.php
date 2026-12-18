<?php

namespace Tests\Architecture;

use Tests\TestCase;

/**
 * Milestone 10, part E: every relative link in README and the documentation points to an existing file;
 * milestone 13: a link to a heading of another document (file.md#heading) points to an existing heading.
 */
class DocumentationLinksTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function documents(): array
    {
        $files = [base_path('README.md'), base_path('CONTRIBUTING.md'), base_path('SECURITY.md'), base_path('CHANGELOG.md'), base_path('examples/README.md'), base_path('tests/Fixtures/README.md')];
        foreach ([base_path('docs'), base_path('examples')] as $root) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'md' && ! str_contains($file->getPathname(), '/docs/milestones/')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * @param  list<string>  $documents
     * @return array{checked: int, broken: list<string>}
     */
    private function brokenLinks(array $documents): array
    {
        $broken = [];
        $checked = 0;

        foreach ($documents as $document) {
            $content = (string) preg_replace('/```.*?```/s', '', (string) file_get_contents($document));
            preg_match_all('/\]\(([^)\s]+)\)/', $content, $matches);

            foreach ($matches[1] as $target) {
                if (preg_match('#^([a-z]+:|\#)#i', $target) === 1) {
                    continue;
                }
                $checked++;
                $parts = explode('#', $target, 2);
                $path = $parts[0];
                $anchor = $parts[1] ?? null;
                $file = dirname($document).'/'.$path;
                if (! file_exists($file) || ($anchor !== null && str_ends_with($path, '.md') && ! in_array(rawurldecode($anchor), self::anchors($file), true))) {
                    $broken[] = str_replace(base_path().'/', '', $document).' → '.$target;
                }
            }
        }

        return ['checked' => $checked, 'broken' => $broken];
    }

    /**
     * Heading anchors of a Markdown file the way GitHub creates them: lower case, punctuation removed,
     * spaces to hyphens (headings in code blocks do not count).
     *
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        $content = (string) preg_replace('/```.*?```/s', '', (string) file_get_contents($file));
        preg_match_all('/^#{1,6}\s+(.+?)\s*#*\s*$/mu', $content, $headings);

        return array_values(array_map(fn (string $heading) => (string) preg_replace('/\s/u', '-', (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', mb_strtolower(strip_tags($heading)))), $headings[1]));
    }

    public function test_relative_links_in_the_documentation_point_to_existing_files(): void
    {
        $result = $this->brokenLinks($this->documents());

        $this->assertGreaterThan(20, $result['checked'], 'The documents do link to each other.');
        $this->assertSame([], $result['broken']);
    }

    public function test_the_check_notices_a_broken_link_and_ignores_urls_anchors_and_code(): void
    {
        $directory = sys_get_temp_dir().'/contexico-links-'.bin2hex(random_bytes(4));
        mkdir($directory);
        file_put_contents($directory.'/a.md', "# Nadpis\n## Únik klíče (od 0.13.0)\n[ok](a.md#nadpis) [s diakritikou](a.md#únik-klíče-od-0130) [web](https://example.org/x) [kotva](#x)\n```\n[v kódu](neni.md)\n## Nadpis v kódu\n```\n[chybí](neexistuje.md) [špatná kotva](a.md#nadpis-v-kódu)");

        $result = $this->brokenLinks([$directory.'/a.md']);

        $this->assertSame(4, $result['checked']);
        $this->assertCount(2, $result['broken']);
        $this->assertStringEndsWith('→ neexistuje.md', $result['broken'][0]);
        $this->assertStringEndsWith('→ a.md#nadpis-v-kódu', $result['broken'][1]);
        unlink($directory.'/a.md');
        rmdir($directory);
    }
}
