<?php

namespace Tests\Feature;

use App\Documents\FileInspector;
use App\Documents\FileTypes;
use App\Documents\PackageType;
use App\Enums\AuditEventType;
use App\Enums\InboxError;
use App\Enums\InboxItemStatus;
use App\Enums\ModuleStatus;
use App\Extraction\PackageText;
use App\Models\ApiClient;
use App\Models\AuditEvent;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InboxItem;
use App\Models\Module;
use App\Models\User;
use App\System\SystemProbe;
use App\Users\UserAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\BuildsDocuments;
use Tests\Concerns\BuildsInbox;
use Tests\Concerns\BuildsPackages;
use Tests\Concerns\PackageTextCases;
use Tests\TestCase;
use ZipArchive;

/**
 * Recognition of Office files at upload and import (milestone 27, part B): the finfo matrix of the brief, the second
 * look into a package finfo does not recognise (N1, refinement 8) and the message for a password-protected or old
 * Office file (N2, refinement 7) on the web, in the external API and in the import; without zip or xmlreader the
 * files are judged as before.
 */
#[Group('extraction-binaries')]
class FileRecognitionTest extends TestCase
{
    use BuildsDocuments, BuildsInbox, BuildsPackages, RefreshDatabase;

    private const CS = 'Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt). Uložte ho bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF.';

    private const EN = 'The file is password protected or in an old Office format (.doc, .xls, .ppt). Save it without a password as .docx, .xlsx or .pptx, or as PDF.';

    private const EXT_TOKEN = 'ctx_rozpoznani-typu-souboru-0123456789abcdefghijklmn';

    private const THUMBNAIL = 'docProps/thumbnail.jpeg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->requirePackageReader();
        Storage::fake('documents');
    }

    /** @return array{error: string|null, mime_type: string} */
    private function inspect(string $path, string $name): array
    {
        return app(FileInspector::class)->inspect($path, $name, (int) filesize($path));
    }

    private function fixturePath(string $name): string
    {
        return base_path('tests/Fixtures/files/'.$name);
    }

    private function finfo(string $path): string
    {
        return FileTypes::detectMimeType($path);
    }

    /**
     * OOXML package that finfo calls a ZIP: a stored 8 kB thumbnail right after the content types pushes the body out
     * of reach of libmagic. $mainType replaces the content type of the main part.
     *
     * @param  array<string, string>  $extra
     * @param  array<string, string>  $types  replacements in the content types
     */
    private function zipLayout(string $extension, ?string $mainType = null, array $extra = [], array $types = []): string
    {
        $parts = $this->packageParts($extension) + $extra;
        if ($mainType !== null) {
            $parts['[Content_Types].xml'] = (string) preg_replace('/(?<=ContentType=")[^"]+\.main\+xml(?=")/', $mainType, $parts['[Content_Types].xml']);
        }
        $first = ['[Content_Types].xml' => strtr($parts['[Content_Types].xml'], $types), self::THUMBNAIL => $this->thumbnail()];

        return $this->writePackage($first + $parts, $extension, [self::THUMBNAIL]);
    }

    /** Valid package of $extension that finfo takes for an ODT: a stored ODT mimetype and 8 kB come before its parts. */
    private function odtLookalike(string $extension): string
    {
        $first = ['mimetype' => $this->packageMimeType('odt'), self::THUMBNAIL => $this->thumbnail()];

        return $this->writePackage($first + $this->packageParts($extension), $extension, ['mimetype', self::THUMBNAIL]);
    }

    /** Stored 8 kB JPEG thumbnail that pushes the following entries out of reach of libmagic. */
    private function thumbnail(): string
    {
        return "\xFF\xD8\xFF\xE0".str_repeat(hash('sha256', 'thumbnail', true), 256)."\xFF\xD9";
    }

    /** Document created through the external API by a module that may attach files. */
    private function externalDocument(): Document
    {
        $module = (new Module)->forceFill(['slug' => 'rozpoznani', 'name' => 'Rozpoznání', 'status' => ModuleStatus::Active, 'manifest' => [], 'granted_scopes' => [], 'granted_events' => []]);
        $module->save();
        (new ApiClient)->forceFill(['module_id' => $module->id, 'name' => 'Rozpoznání', 'token_prefix' => 'ctx_rozpozna', 'token_hash' => hash('sha256', self::EXT_TOKEN), 'scopes' => ['documents:create', 'files:write']])->save();
        $payload = [...$this->documentPayload($this->makeType()), 'on_behalf_of_user_id' => User::factory()->create()->id];
        $id = (int) $this->withHeader('Authorization', 'Bearer '.self::EXT_TOKEN)->postJson('/api/ext/v1/documents', $payload)->assertCreated()->json('data.id');

        return Document::query()->whereKey($id)->firstOrFail();
    }

    /**
     * Attaches $file to $document through the external API.
     *
     * @return TestResponse<Response>
     */
    private function postExternal(Document $document, UploadedFile $file): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.self::EXT_TOKEN)->post("/api/ext/v1/documents/{$document->id}/files", ['file' => $file], ['Accept' => 'application/json']);
    }

    /** Upload of the built file at $path under the name $name. */
    private static function built(string $path, string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
    }

    /** ODF package with the mimetype at index 18 (finfo: application/zip) holding $mimetype, without content.xml when $content is false. */
    private function lateMimetype(string $extension, ?string $mimetype = null, bool $content = true): string
    {
        $path = $this->odfPackage($extension, 18);
        $zip = new ZipArchive;
        $zip->open($path);
        if ($mimetype !== null) {
            $zip->addFromString('mimetype', $mimetype);
            $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
        }
        if (! $content) {
            $zip->deleteName('content.xml');
        }
        $zip->close();

        return $path;
    }

    /** Rewrites the number of entries the end of central directory record of $path claims. */
    private function claimEntries(string $path, int $claimed): string
    {
        $bytes = $this->readPackage($path);
        file_put_contents($path, substr_replace($bytes, pack('vv', $claimed, $claimed), $this->endOfCentralDirectory($bytes) + 8, 4));

        return $path;
    }

    private function withoutExtension(string $missing): void
    {
        $this->app->instance(SystemProbe::class, new class($missing) extends SystemProbe
        {
            public function __construct(private readonly string $missing) {}

            public function extensionLoaded(string $name): bool
            {
                return $name !== $this->missing && parent::extensionLoaded($name);
            }
        });
    }

    public function test_the_finfo_matrix_of_the_brief_and_what_the_inspection_makes_of_it(): void
    {
        $docx = $this->packageMimeType('docx');
        $xlsx = $this->packageMimeType('xlsx');
        $pptx = $this->packageMimeType('pptx');
        $macros = $this->packageParts('docx');
        $macros['[Content_Types].xml'] = str_replace('wordprocessingml.document.main+xml', 'x', $macros['[Content_Types].xml']);
        $macros['[Content_Types].xml'] = str_replace('application/vnd.openxmlformats-officedocument.x', 'application/vnd.ms-word.document.macroEnabled.main+xml', $macros['[Content_Types].xml']);

        // label => [path, name, finfo, error, stored MIME]
        $rows = [
            'DOCX in the order of Word' => [$this->packageFile('docx'), 'a.docx', $docx, null, $docx],
            'XLSX in the order of Word' => [$this->packageFile('xlsx'), 'a.xlsx', $xlsx, null, $xlsx],
            'PPTX in the order of Word' => [$this->packageFile('pptx'), 'a.pptx', $pptx, null, $pptx],
            'DOCX with docProps first' => [$this->packageFile('docx', ['docProps/core.xml', 'docProps/app.xml']), 'a.docx', $docx, null, $docx],
            'DOCX from LibreOffice' => [$this->fixturePath('package-text.docx'), 'a.docx', $docx, null, $docx],
            'XLSX from LibreOffice' => [$this->fixturePath('package-sheet.xlsx'), 'a.xlsx', $xlsx, null, $xlsx],
            'PPTX from LibreOffice' => [$this->fixturePath('package-slides.pptx'), 'a.pptx', $pptx, null, $pptx],
            'DOCX with 8 kB before the body' => [$this->zipLayout('docx'), 'a.docx', 'application/zip', null, $docx],
            'XLSX with 8 kB before the body' => [$this->zipLayout('xlsx'), 'a.xlsx', 'application/zip', null, $xlsx],
            'PPTX with 8 kB before the body' => [$this->zipLayout('pptx'), 'a.pptx', 'application/zip', null, $pptx],
            'DOCX in the layout of Word for Mac' => [$this->macLayoutPackage(), 'a.docx', 'application/octet-stream', null, $docx],
            'DOCX fixture in the layout of Word for Mac' => [$this->fixturePath('package-mac-layout.docx'), 'a.docx', 'application/octet-stream', null, $docx],
            'ODT from LibreOffice' => [$this->fixturePath('package-text.odt'), 'a.odt', $this->packageMimeType('odt'), null, $this->packageMimeType('odt')],
            'ODS from LibreOffice' => [$this->fixturePath('package-sheet.ods'), 'a.ods', $this->packageMimeType('ods'), null, $this->packageMimeType('ods')],
            'ODP from LibreOffice' => [$this->fixturePath('package-slides.odp'), 'a.odp', $this->packageMimeType('odp'), null, $this->packageMimeType('odp')],
            'password-protected ODT' => [$this->fixturePath('package-protected.odt'), 'a.odt', $this->packageMimeType('odt'), null, $this->packageMimeType('odt')],
            'ODT with a deflated mimetype' => [$this->odfPackage('odt', 0, false), 'a.odt', 'application/zip', null, $this->packageMimeType('odt')],
            'ODT with the mimetype second' => [$this->odfPackage('odt', 1), 'a.odt', 'application/zip', null, $this->packageMimeType('odt')],
            'ODP with the mimetype at index 18' => [$this->odfPackage('odp', 18), 'a.odp', 'application/zip', null, $this->packageMimeType('odp')],
            'ODS fixture with the mimetype at index 18' => [$this->fixturePath('package-mimetype-late.ods'), 'a.ods', 'application/zip', null, $this->packageMimeType('ods')],
            'DOCX with macros in the order of Word' => [$this->writePackage($macros + ['word/vbaProject.bin' => 'macros'], 'docx'), 'a.docx', $docx, null, $docx],
            'plain ZIP renamed to .docx' => [$this->fixturePath('plain.zip'), 'report.docx', 'application/zip', FileInspector::TYPE_MISMATCH, 'application/zip'],
            'plain ZIP renamed to .ods' => [$this->fixturePath('plain.zip'), 'report.ods', 'application/zip', FileInspector::TYPE_MISMATCH, 'application/zip'],
        ];
        foreach ($rows as $label => [$path, $name, $finfo, $error, $mime]) {
            $this->assertSame($finfo, $this->finfo($path), "finfo: $label");
            $this->assertSame(['error' => $error, 'mime_type' => $mime], $this->inspect($path, $name), $label);
        }

        // OLE compound files: finfo differs by case (application/encrypted, msword, …) and is not asserted (assumption 3).
        $containers = [
            'protected DOCX from LibreOffice' => [$this->fixturePath('package-protected.docx'), 'a.docx'],
            'protected XLSX from LibreOffice' => [$this->fixturePath('package-protected.xlsx'), 'a.xlsx'],
            'built container named .docx' => [$this->oleContainer('docx'), 'a.docx'],
            'built container named .xlsx' => [$this->oleContainer('xlsx'), 'a.xlsx'],
            'built container named .pptx' => [$this->oleContainer('pptx'), 'a.pptx'],
            'old Word file renamed to .docx' => [$this->legacyContainer('docx', 'WordDocument', '1Table'), 'a.docx'],
            'old Excel file renamed to .xlsx' => [$this->legacyContainer('xlsx', 'Workbook'), 'a.xlsx'],
            'old PowerPoint file renamed to .pptx' => [$this->legacyContainer('pptx', 'PowerPoint Document', 'Current User'), 'a.pptx'],
            'old Excel file renamed to .docx' => [$this->legacyContainer('docx', 'Workbook'), 'a.DOCX'],
        ];
        foreach ($containers as $label => [$path, $name]) {
            $finfo = $this->finfo($path);
            $this->assertNotContains($finfo, FileTypes::OFFICE_MIME_TYPES, "finfo does not recognise: $label");
            $this->assertSame(['error' => FileInspector::PROTECTED_OR_LEGACY, 'mime_type' => $finfo], $this->inspect($path, $name), $label);
        }
    }

    public function test_the_second_look_refuses_macros_templates_slide_shows_and_other_types(): void
    {
        $rows = [
            'DOCX with macros' => [$this->zipLayout('docx', 'application/vnd.ms-word.document.macroEnabled.main+xml', ['word/vbaProject.bin' => 'macros']), 'a.docx'],
            'DOCX template' => [$this->zipLayout('docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml'), 'a.docx'],
            'XLSX with macros' => [$this->zipLayout('xlsx', 'application/vnd.ms-excel.sheet.macroEnabled.main+xml', ['xl/vbaProject.bin' => 'macros']), 'a.xlsx'],
            'XLSX template' => [$this->zipLayout('xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.template.main+xml'), 'a.xlsx'],
            'PPSX (slide show)' => [$this->zipLayout('pptx', 'application/vnd.openxmlformats-officedocument.presentationml.slideshow.main+xml'), 'a.pptx'],
            'PPTX with macros' => [$this->zipLayout('pptx', 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml'), 'a.pptx'],
            'XLSX named .docx' => [$this->zipLayout('xlsx'), 'a.docx'],
            'DOCX named .pptx' => [$this->zipLayout('docx'), 'a.pptx'],
            'ODS without content.xml' => [$this->lateMimetype('ods', null, false), 'a.ods'],
            'ODS template' => [$this->lateMimetype('ods', 'application/vnd.oasis.opendocument.spreadsheet-template'), 'a.ods'],
            'ODT named .ods' => [$this->lateMimetype('odt'), 'a.ods'],
            'ODS with a longer mimetype' => [$this->lateMimetype('ods', 'application/vnd.oasis.opendocument.spreadsheet.x'), 'a.ods'],
            'OLE container named .odt' => [$this->oleContainer('odt'), 'a.odt'],
            'OLE container named .pdf' => [$this->oleContainer('pdf'), 'a.pdf'],
            'DOCX named .pdf' => [$this->macLayoutPackage(), 'a.pdf'],
            'more than 10 000 entries claimed' => [$this->claimEntries($this->zipLayout('docx'), 10001), 'a.docx'],
            'more than 10 000 entries' => [$this->claimEntries($this->odfPackage('odt', 18), 10001), 'a.odt'],
        ];
        foreach ($rows as $label => [$path, $name]) {
            $finfo = $this->finfo($path);
            $this->assertSame(['error' => FileInspector::TYPE_MISMATCH, 'mime_type' => $finfo], $this->inspect($path, $name), $label);
        }
        $this->assertSame('application/zip', $this->finfo($this->zipLayout('docx', 'application/vnd.ms-word.document.macroEnabled.main+xml')), 'The macro file really takes the second look.');
        $this->assertSame(['error' => null, 'mime_type' => $this->packageMimeType('ods')], $this->inspect($this->lateMimetype('ods', $this->packageMimeType('ods')."\n"), 'a.ods'), 'The mimetype with a newline still counts.');
    }

    public function test_the_second_look_is_only_for_what_finfo_calls_a_zip_or_unknown_data(): void
    {
        $rows = [
            'DOCX that finfo calls an ODT' => [$this->odtLookalike('docx'), 'docx', $this->packageMimeType('odt')],
            'PDF with a DOCX appended' => [$this->prefixedPackage((string) file_get_contents($this->fixturePath('sample.pdf')), $this->packageFile('docx'), 'docx'), 'docx', 'application/pdf'],
            'PNG with an XLSX appended' => [$this->prefixedPackage((string) file_get_contents($this->fixturePath('sample.png')), $this->packageFile('xlsx'), 'xlsx'), 'xlsx', 'image/png'],
        ];
        foreach ($rows as $label => [$path, $extension, $finfo]) {
            $this->assertSame($finfo, $this->finfo($path), "finfo: $label");
            $this->assertTrue((new PackageType(10000))->matches($path, $this->packageMimeType($extension)), "The package itself is valid: $label");
            $this->assertSame(['error' => FileInspector::TYPE_MISMATCH, 'mime_type' => $finfo], $this->inspect($path, 'a.'.$extension), $label);
        }
    }

    public function test_a_part_name_with_a_null_byte_or_of_a_directory_is_a_mismatch_on_the_web_in_the_api_and_in_the_import(): void
    {
        $main = 'PartName="/word/document.xml"';
        $files = [
            'nulovy-bajt.docx' => $this->zipLayout('docx', null, [], [$main => 'PartName="/word/document.xml%00junk"']),
            'adresar.docx' => $this->zipLayout('docx', null, ['word/' => ''], [$main => 'PartName="/word/"']),
        ];
        foreach ($files as $name => $path) {
            $this->assertSame('application/zip', $this->finfo($path), "The second look is taken: $name");
            $this->assertSame(['error' => FileInspector::TYPE_MISMATCH, 'mime_type' => 'application/zip'], $this->inspect($path, $name), $name);
        }

        $user = User::factory()->create();
        $document = $this->makeDocument($user);
        Sanctum::actingAs($user);
        foreach ($files as $name => $path) {
            $this->postFile($document, self::built($path, $name))->assertUnprocessable()->assertJsonPath('errors.file.0', 'Obsah souboru neodpovídá jeho příponě.');
        }
        $external = $this->externalDocument();
        foreach ($files as $name => $path) {
            $this->postExternal($external, self::built($path, $name))->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.fields.file.0', 'Obsah souboru neodpovídá jeho příponě.');
        }
        $this->assertDatabaseCount('document_files', 0);

        foreach ($files as $name => $path) {
            $this->drop($name, (string) file_get_contents($path));
        }
        $summary = $this->scan();

        $this->assertSame([0, 2, 0], [$summary['imported'], $summary['rejected'], $summary['failed']], 'Rejected, not a crash of the take-over.');
        foreach (array_keys($files) as $name) {
            $item = InboxItem::query()->where('original_name', $name)->sole();
            $this->assertSame([InboxItemStatus::Failed, InboxError::UnsupportedType, InboxItem::ARCHIVE_REJECTED], [$item->status, $item->error_code, $item->archive_kind], $name);
        }
    }

    public function test_old_office_extensions_stay_not_allowed_before_the_content_is_looked_at(): void
    {
        foreach (['a.doc' => 'WordDocument', 'a.xls' => 'Workbook', 'a.ppt' => 'PowerPoint Document'] as $name => $stream) {
            $this->assertSame(['error' => FileInspector::TYPE_NOT_ALLOWED, 'mime_type' => ''], $this->inspect($this->legacyContainer('docx', $stream), $name));
        }
        $this->assertSame(['error' => FileInspector::TYPE_NOT_ALLOWED, 'mime_type' => ''], $this->inspect($this->packageFile('docx'), 'a.docm'));

        config(['contexico.documents.allowed_types' => ['pdf', 'xlsx']]);
        $this->assertSame(FileInspector::TYPE_NOT_ALLOWED, $this->inspect($this->oleContainer('docx'), 'a.docx')['error'], 'The allowlist comes first.');
        $this->assertSame(FileInspector::PROTECTED_OR_LEGACY, $this->inspect($this->oleContainer('xlsx'), 'a.xlsx')['error']);
    }

    public function test_without_zip_or_xmlreader_the_files_are_judged_as_before(): void
    {
        foreach (['zip', 'xmlreader'] as $missing) {
            $this->withoutExtension($missing);

            $this->assertSame(['error' => FileInspector::TYPE_MISMATCH, 'mime_type' => 'application/octet-stream'], $this->inspect($this->fixturePath('package-mac-layout.docx'), 'a.docx'), "without $missing");
            $this->assertSame(['error' => FileInspector::TYPE_MISMATCH, 'mime_type' => 'application/zip'], $this->inspect($this->fixturePath('package-mimetype-late.ods'), 'a.ods'), "without $missing");
            $this->assertSame(['error' => null, 'mime_type' => $this->packageMimeType('docx')], $this->inspect($this->fixturePath('package-text.docx'), 'a.docx'), "finfo alone, without $missing");
            $this->assertSame(FileInspector::PROTECTED_OR_LEGACY, $this->inspect($this->fixturePath('package-protected.docx'), 'a.docx')['error'], "the signature needs no extension, without $missing");
        }
    }

    public function test_the_web_upload_explains_a_protected_or_old_file_in_the_language_of_the_user(): void
    {
        $user = User::factory()->create();
        $document = $this->makeDocument($user);
        Sanctum::actingAs($user);

        $this->postFile($document, self::upload('package-protected.docx', 'smlouva.docx'))->assertUnprocessable()->assertJsonPath('errors.file.0', self::CS);
        $this->postFile($document, self::upload('package-protected.xlsx', 'cenik.xlsx'))->assertUnprocessable()->assertJsonPath('errors.file.0', self::CS);
        $legacy = UploadedFile::fake()->createWithContent('stary.pptx', (string) file_get_contents($this->legacyContainer('pptx', 'PowerPoint Document', 'Current User')));
        $this->postFile($document, $legacy)->assertUnprocessable()->assertJsonPath('errors.file.0', self::CS);
        $this->postFile($document, self::upload('package-protected.docx', 'smlouva.doc'))->assertUnprocessable()->assertJsonPath('errors.file.0', 'Tento typ souboru není povolen.');
        $this->postFile($document, self::upload('plain.zip', 'report.docx'))->assertUnprocessable()->assertJsonPath('errors.file.0', 'Obsah souboru neodpovídá jeho příponě.');
        $this->assertDatabaseCount('document_files', 0);
        $this->assertSame([], Storage::disk('documents')->allFiles());

        Sanctum::actingAs(app(UserAccounts::class)->setLocale($user, 'en'));
        $this->postFile($document, self::upload('package-protected.docx', 'contract.docx'))->assertUnprocessable()->assertJsonPath('errors.file.0', self::EN);
        $this->assertSame(self::EN, trans('dms.validation.file_protected_or_legacy', [], 'en'));
        $this->assertSame(self::CS, trans('dms.validation.file_protected_or_legacy', [], 'cs'));
    }

    public function test_the_web_upload_stores_packages_finfo_does_not_recognise_with_their_canonical_type(): void
    {
        $user = User::factory()->create();
        $document = $this->makeDocument($user);
        Sanctum::actingAs($user);

        $this->postFile($document, self::upload('package-mac-layout.docx', 'Smlouva Mac.docx'))->assertCreated()->assertJsonPath('data.mime_type', $this->packageMimeType('docx'));
        $this->postFile($document, self::upload('package-mimetype-late.ods', 'Ceník.ods', 'application/zip'))->assertCreated()->assertJsonPath('data.mime_type', $this->packageMimeType('ods'));

        $this->assertSame([$this->packageMimeType('docx'), $this->packageMimeType('ods')], DocumentFile::query()->orderBy('id')->pluck('mime_type')->all());
        $this->assertSame($this->packageMimeType('ods'), AuditEvent::query()->where('event', AuditEventType::FileUploaded->value)->latest('id')->firstOrFail()->context['mime_type'] ?? null);
        $this->assertSame((string) file_get_contents($this->fixturePath('package-mimetype-late.ods')), Storage::disk('documents')->get(DocumentFile::query()->latest('id')->firstOrFail()->storage_key));
    }

    public function test_the_external_api_has_the_same_checks_and_messages(): void
    {
        $document = $this->externalDocument();
        $post = fn (UploadedFile $file) => $this->postExternal($document, $file);

        $post(self::upload('package-protected.docx', 'smlouva.docx'))->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.fields.file.0', self::CS);
        $post(self::upload('plain.zip', 'report.docx'))->assertUnprocessable()->assertJsonPath('error.fields.file.0', 'Obsah souboru neodpovídá jeho příponě.');
        $this->assertSame(0, $document->activeFiles()->count());

        $post(self::upload('package-mac-layout.docx', 'smlouva.docx'))->assertCreated()->assertJsonPath('data.mime_type', $this->packageMimeType('docx'));
        $post(self::upload('package-slides.pptx', 'prezentace.pptx'))->assertCreated()->assertJsonPath('data.mime_type', $this->packageMimeType('pptx'));
        $this->assertSame(2, $document->activeFiles()->count());
    }

    public function test_the_import_rejects_a_protected_or_old_file_with_its_own_code_and_takes_unrecognised_packages(): void
    {
        $this->dropFixture('package-protected.docx', 'smlouva.docx');
        $this->drop('stary.xlsx', (string) file_get_contents($this->legacyContainer('xlsx', 'Workbook')));
        $this->dropFixture('package-protected.docx', 'smlouva.doc');
        $this->dropFixture('plain.zip', 'balik.docx');
        $this->dropFixture('package-mac-layout.docx', 'mac.docx');
        $this->dropFixture('package-mimetype-late.ods', 'cenik.ods');

        $summary = $this->scan();

        $this->assertSame(2, $summary['imported']);
        $this->assertSame(4, $summary['rejected']);
        $item = fn (string $name) => InboxItem::query()->where('original_name', $name)->sole();
        foreach (['smlouva.docx', 'stary.xlsx'] as $name) {
            $this->assertSame([InboxItemStatus::Failed, InboxError::ProtectedOrLegacy, InboxItem::ARCHIVE_REJECTED], [$item($name)->status, $item($name)->error_code, $item($name)->archive_kind], $name);
            $this->assertFalse($item($name)->error_code?->isRetryable(), 'Not retried: the file is in the rejected archive.');
            $this->assertNull($item($name)->storage_key);
        }
        $this->assertSame(InboxError::UnsupportedType, $item('smlouva.doc')->error_code, 'The extension is checked before the content.');
        $this->assertSame(InboxError::UnsupportedType, $item('balik.docx')->error_code, 'A plain ZIP stays a type not allowed.');
        $this->assertSame([InboxItemStatus::New, $this->packageMimeType('docx')], [$item('mac.docx')->status, $item('mac.docx')->mime_type]);
        $this->assertSame([InboxItemStatus::New, $this->packageMimeType('ods')], [$item('cenik.ods')->status, $item('cenik.ods')->mime_type]);

        $failed = AuditEvent::query()->where('event', AuditEventType::InboxItemFailed->value)->where('subject_id', $item('smlouva.docx')->id)->sole();
        $this->assertSame(['item_id' => $item('smlouva.docx')->id, 'error_code' => 'protected_or_legacy'], $failed->context);
        $this->assertSame(self::CS, trans('dms.inbox.errors.protected_or_legacy', [], 'cs'));
        $this->assertSame(self::EN, trans('dms.inbox.errors.protected_or_legacy', [], 'en'));
        $this->assertSame('protected_or_legacy', InboxError::ProtectedOrLegacy->value);
        $this->assertLessThanOrEqual(32, strlen(InboxError::ProtectedOrLegacy->value), 'inbox_items.error_code is string(32).');
    }

    public function test_the_six_office_types_are_allowed_by_default_in_the_order_of_the_allowlist(): void
    {
        $this->assertSame(['pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'png', 'jpg', 'txt'], array_keys(FileTypes::MIME_TYPES));
        $this->assertSame(array_keys(FileTypes::MIME_TYPES), FileTypes::allowed());
        $this->assertSame(array_values($this->officeMimeTypes()), FileTypes::OFFICE_MIME_TYPES);
        foreach ($this->officeMimeTypes() as $extension => $mime) {
            $this->assertSame([$mime], FileTypes::MIME_TYPES[$extension]);
        }
        $this->assertSame(array_keys(PackageText::FORMATS), FileTypes::OFFICE_MIME_TYPES, 'The reader reads exactly these types.');

        config(['contexico.documents.allowed_types' => ['odp', 'pdf', 'pptx']]);
        $this->assertSame(['pdf', 'pptx', 'odp'], FileTypes::allowed(), 'The list only narrows, in the order of the allowlist.');
    }

    /** @return array<string, string> */
    private function officeMimeTypes(): array
    {
        return PackageTextCases::OFFICE_MIME_TYPES;
    }
}
