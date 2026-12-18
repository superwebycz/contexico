<?php

namespace App\Extraction;

use App\Enums\ExtractionError;
use XMLReader;

/**
 * The only way the package reader opens XML: a stream reader over CountingStream with LIBXML_NONET only, so entities
 * are never substituted and no DTD or network resource is loaded. A DOCTYPE makes the part corrupt (an old ODF
 * manifest may keep one without an internal subset), libxml errors are collected internally and the global libxml
 * state is restored afterwards. A visited empty element gets its end too; skipped content is parsed without visits.
 * No Laravel: it runs in the package text subprocess and in the web process.
 */
final class SafeXml
{
    public const ELEMENT = 1;

    public const TEXT = 3;

    public const END = 15;

    /** Visitor result: go on with the next node. */
    public const NEXT = 0;

    /** Visitor result on an element start: skip its content and its end. */
    public const SKIP = 1;

    /** Visitor result on an element start: skip its content but visit its end. */
    public const MUTE = 2;

    /** Visitor result: stop reading. */
    public const STOP = 3;

    /** Current node: ELEMENT, END or TEXT (set by the reader; read only). */
    public int $type = 0;

    /** Local name of the current element (read only). */
    public string $name = '';

    /** Namespace URI of the current element (read only). */
    public string $space = '';

    /** Wraps the reader that read() opened. */
    private function __construct(private readonly XMLReader $reader) {}

    /** Whether the xmlreader extension is loaded. */
    public static function available(): bool
    {
        return class_exists(XMLReader::class);
    }

    /**
     * Reads the XML of $source node by node with at most $cap bytes. $visit gets the reader on the root element, on
     * every start and end of an element named in $names (all when null) and on every text node, and returns NEXT,
     * SKIP, MUTE or STOP. A skipped content is still parsed and counted, only not visited. Closes $source.
     *
     * @param  resource  $source
     * @param  callable(self): int  $visit
     * @param  array<string, true>|null  $names
     * @param  array{string, list<string>}|null  $root  local name and namespaces the root element must have
     * @return int|null bytes of the whole source when it was read to its end, null when $visit stopped the reading
     *
     * @throws ExtractionException too_large over the cap, corrupt_file on a read or XML error, a DOCTYPE or another root
     */
    public static function read($source, int $cap, callable $visit, ?array $names = null, ?array $root = null, bool $plainDoctype = false): ?int
    {
        $uri = CountingStream::open($source, $cap);
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            $complete = $reader->open($uri, null, LIBXML_NONET)
                ? self::visit(new self($reader), $visit, $names, $root, $plainDoctype)
                : throw new ExtractionException(ExtractionError::CorruptFile);
            self::assertReadable($uri);
            if (! $complete) {
                return null;
            }
            CountingStream::drain($uri);
            self::assertReadable($uri);

            return CountingStream::bytes($uri);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            CountingStream::close($uri);
        }
    }

    /** Whether the current node is the element (start or end) $name in one of $namespaces. */
    public function is(string $name, string ...$namespaces): bool
    {
        return $this->name === $name && in_array($this->space, $namespaces, true);
    }

    /** Text of the current text node. */
    public function text(): string
    {
        return $this->reader->value;
    }

    /** Attribute of the current element without a namespace, or in the first of $namespaces that has it. */
    public function attribute(string $name, string ...$namespaces): ?string
    {
        if ($namespaces === []) {
            return $this->reader->getAttribute($name);
        }
        foreach ($namespaces as $namespace) {
            $value = $this->reader->getAttributeNs($name, $namespace);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Calls $visit on the nodes; false when $visit stopped. The end of an empty element is visited too.
     *
     * @param  callable(self): int  $visit
     * @param  array<string, true>|null  $names
     * @param  array{string, list<string>}|null  $root
     *
     * @throws ExtractionException corrupt_file on a DOCTYPE, an entity reference or another root
     */
    private static function visit(self $xml, callable $visit, ?array $names, ?array $root, bool $plainDoctype): bool
    {
        $reader = $xml->reader;
        $rooted = false;
        $more = $reader->read();
        while ($more) {
            $node = $reader->nodeType;
            $advance = true;
            if ($node === XMLReader::ELEMENT || $node === XMLReader::END_ELEMENT) {
                $name = $reader->localName;
                if (! $rooted || $names === null || isset($names[$name])) {
                    $start = $node === XMLReader::ELEMENT;
                    $empty = $start && $reader->isEmptyElement;
                    $xml->type = $start ? self::ELEMENT : self::END;
                    $xml->name = $name;
                    $xml->space = $reader->namespaceURI;
                    if (! $rooted && $root !== null && ! $xml->is($root[0], ...$root[1])) {
                        throw new ExtractionException(ExtractionError::CorruptFile);
                    }
                    $rooted = true;
                    $code = $visit($xml);
                    if ($code === self::STOP) {
                        return false;
                    }
                    if ($start && ! $empty && $code !== self::NEXT) {
                        $more = $reader->next();
                        $advance = false;
                    }
                    if (($empty && $code !== self::SKIP) || ($start && $code === self::MUTE)) {
                        $xml->type = self::END;
                        if ($visit($xml) === self::STOP) {
                            return false;
                        }
                    }
                }
            } elseif ($node === XMLReader::TEXT || $node === XMLReader::CDATA || $node === XMLReader::WHITESPACE || $node === XMLReader::SIGNIFICANT_WHITESPACE) {
                $xml->type = self::TEXT;
                if ($visit($xml) === self::STOP) {
                    return false;
                }
            } elseif ($node === XMLReader::ENTITY_REF || ($node === XMLReader::DOC_TYPE && (! $plainDoctype || self::declares($reader->readOuterXml())))) {
                throw new ExtractionException(ExtractionError::CorruptFile);
            }
            if ($advance) {
                $more = $reader->read();
            }
        }

        return true;
    }

    /** Whether a DOCTYPE has an internal subset or declares an entity. */
    private static function declares(string $doctype): bool
    {
        return str_contains($doctype, '[') || stripos($doctype, '<!ENTITY') !== false;
    }

    /**
     * @throws ExtractionException too_large when the source exceeded the cap, corrupt_file on a failed read or an
     *                             XML error
     */
    private static function assertReadable(string $uri): void
    {
        if (CountingStream::capped($uri)) {
            throw new ExtractionException(ExtractionError::TooLarge);
        }
        if (CountingStream::failed($uri)) {
            throw new ExtractionException(ExtractionError::CorruptFile);
        }
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new ExtractionException(ExtractionError::CorruptFile);
            }
        }
    }
}
