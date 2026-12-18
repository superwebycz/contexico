<?php

namespace Tests\Concerns;

use App\Enums\ExtractionMethod;
use App\Extraction\TextExtractor;
use App\Models\Department;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeTextExtractor;

/**
 * The verification set of milestone 25 (part 0 of the brief) in the test database. Everything goes through the real
 * paths: the author creates the documents and uploads the attachments through the API, the text comes from the real
 * extraction (a fake extractor only supplies the PDF text, the empty Word file is read by the real one and has no
 * text), approval goes through submit and approve. The one exception is the removed attachment of the invoice: it is
 * only marked removed, so its finished text stays (the API removal clears it), and a citation of it must still be
 * rejected.
 *
 * Fakes the documents disk, leaves no user signed in and restores the text extractor and the temporary directory.
 */
trait BuildsDocumentAssistantCases
{
    use BuildsApprovals, BuildsFileTexts, BuildsPackages;

    protected function buildDocumentAssistantCases(): DocumentAssistantCases
    {
        $this->requirePackageReader();
        Storage::fake('documents');
        $previousTemp = config('contexico.extraction.temp_dir');
        $temp = storage_path('framework/testing/assistant-cases-'.getmypid());
        config(['contexico.extraction.temp_dir' => $temp]);
        $previousExtractor = $this->app->isShared(TextExtractor::class) ? $this->app->make(TextExtractor::class) : null;

        try {
            return $this->createDocumentAssistantCases();
        } finally {
            if ($previousExtractor === null) {
                $this->app->forgetInstance(TextExtractor::class);
            } else {
                $this->app->instance(TextExtractor::class, $previousExtractor);
            }
            config(['contexico.extraction.temp_dir' => $previousTemp]);
            File::deleteDirectory($temp);
            Auth::forgetGuards();
        }
    }

    /**
     * The contract of the set: about 34 000 characters of Czech clauses, the termination article with
     * DocumentAssistantCases::TERMINATION_SENTENCE in the middle, the schedules of works in the appendices.
     */
    protected static function longContractText(): string
    {
        $works = ['výměna oken a balkonových dveří', 'oprava střešní krytiny a klempířských prvků', 'zateplení obvodového pláště kontaktním systémem', 'výměna stoupacích rozvodů studené a teplé vody',
            'rekonstrukce elektroinstalace společných prostor', 'sanace lodžií a výměna zábradlí', 'výměna vstupních a sklepních dveří', 'malby a nátěry schodiště a chodeb'];
        $units = ['ks', 'm²', 'm²', 'bm', 'kpl', 'm²', 'ks', 'm²'];
        $houses = ['Pod Lipovou 1520', 'Pod Lipovou 1522', 'Javorová 88', 'Javorová 90', 'Habrová 7'];

        $lines = [
            'SMLOUVA O DÍLO č. SD-2027/118',
            'uzavřená podle § 2586 a násl. zákona č. 89/2012 Sb., občanského zákoníku, ve znění pozdějších předpisů',
            'Objednatel: Bytové družstvo Pod Lipovou, se sídlem Pod Lipovou 1520/14, 602 00 Brno, zastoupené předsedou představenstva Ing. Petrem Horákem',
            'Zhotovitel: Stavební dílna Vrbovec s.r.o., se sídlem Průmyslová 8, 664 42 Modřice, zastoupená jednatelkou Mgr. Janou Kubíčkovou',
            'Článek I – Předmět smlouvy',
            '1.1 Zhotovitel se zavazuje provést pro objednatele na svůj náklad a nebezpečí dílo „Revitalizace bytových domů Pod Lipovou“ (dále jen „dílo“) v rozsahu a za podmínek této smlouvy a objednatel se zavazuje dílo převzít a zaplatit zhotoviteli cenu díla.',
        ];
        for ($n = 0; $n < 40; $n++) {
            $lines[] = sprintf('1.%d Součástí díla je %s v domě %s v rozsahu oddílu %d výkazu výměr v příloze č. 1, včetně souvisejících bouracích a zednických prací, odvozu a ekologické likvidace odpadu.', $n + 2, $works[$n % 8], $houses[intdiv($n, 8)], $n + 1);
        }

        $lines[] = 'Článek II – Doba plnění';
        $lines[] = '2.1 Zhotovitel zahájí provádění díla do deseti pracovních dnů ode dne protokolárního předání staveniště a dokončí dílo nejpozději do 30. 11. 2027.';
        for ($n = 0; $n < 20; $n++) {
            $lines[] = sprintf('2.%d Práce v domě %s (%s) budou zahájeny nejpozději %d. %d. 2027 a dokončeny nejpozději %d. %d. 2027; zhotovitel oznámí zahájení prací objednateli a nájemcům bytů alespoň pět pracovních dnů předem.',
                $n + 2, $houses[$n % 5], $works[$n % 8], 1 + ($n * 7) % 28, 3 + intdiv($n, 3), 1 + ($n * 11) % 28, 4 + intdiv($n, 3));
        }

        array_push($lines,
            'Článek III – Cena díla',
            '3.1 Cena díla je sjednána dohodou smluvních stran jako cena nejvýše přípustná; činí součet cen oddílů přílohy č. 1, nejvýše však 18 740 000 Kč bez DPH. K ceně bude připočtena daň z přidané hodnoty v sazbě podle právních předpisů účinných ke dni uskutečnění zdanitelného plnění.',
            '3.2 Cena díla zahrnuje veškeré náklady zhotovitele nutné k řádnému provedení díla, zejména náklady na materiál, dopravu, zařízení staveniště, energie, zkoušky, revize a likvidaci odpadu.',
            '3.3 Cenu díla lze změnit pouze písemným dodatkem k této smlouvě, a to jen při změně rozsahu díla na žádost objednatele nebo při změně sazby daně z přidané hodnoty.',
            'Článek IV – Platební podmínky',
            '4.1 Objednatel nebude poskytovat zálohy. Cena díla bude hrazena měsíčně na základě faktur vystavených zhotovitelem podle soupisu skutečně provedených prací odsouhlaseného technickým dozorem objednatele.',
            '4.2 Splatnost faktur činí třicet dní ode dne jejich doručení objednateli. Faktura musí obsahovat náležitosti daňového dokladu; neobsahuje-li je, objednatel ji vrátí a lhůta splatnosti běží znovu ode dne doručení opravené faktury.',
            '4.3 Objednatel je oprávněn zadržet deset procent z každé fakturované částky jako zádržné, které uvolní do třiceti dnů po odstranění všech vad a nedodělků uvedených v protokolu o předání a převzetí díla.',
            'Článek V – Provádění díla',
            '5.1 Zhotovitel provádí dílo samostatně, s odbornou péčí a v souladu s projektovou dokumentací, technickými normami a pokyny objednatele. Na nevhodnost pokynů objednatele zhotovitel upozorní písemně bez zbytečného odkladu.',
            '5.2 Zhotovitel vede ode dne převzetí staveniště stavební deník, do kterého zapisuje všechny skutečnosti rozhodné pro plnění smlouvy. Technický dozor objednatele kontroluje deník nejméně jednou týdně.',
            '5.3 Práce spojené s hlukem a prašností smí zhotovitel provádět v pracovních dnech od 7:30 do 18:00 hodin; o víkendech a svátcích jen s předchozím písemným souhlasem objednatele.',
            '5.4 Zhotovitel odpovídá za pořádek a čistotu na staveništi i ve společných prostorách domů a odstraní odpady vzniklé jeho činností na své náklady.',
            'Článek VI – Předání a převzetí díla',
            '6.1 Dílo je dokončeno, je-li provedeno bez vad a nedodělků bránících jeho užívání a předá-li zhotovitel objednateli doklady o provedených zkouškách, revizní zprávy a dokumentaci skutečného provedení.',
            '6.2 O předání a převzetí díla sepíší smluvní strany protokol, v němž uvedou zjištěné vady a nedodělky a lhůty k jejich odstranění. Objednatel není povinen převzít dílo, které vykazuje vady.',
            'Článek VII – Odpovědnost za vady a záruka',
            '7.1 Zhotovitel poskytuje na dílo záruku za jakost v délce šedesáti měsíců ode dne převzetí díla; na výrobky se zárukou výrobce platí záruka výrobce, nejméně však dvacet čtyři měsíců.',
            '7.2 Vady zjištěné v záruční době oznámí objednatel zhotoviteli písemně. Zhotovitel zahájí odstraňování vady do pěti pracovních dnů od doručení oznámení, u havárie do dvaceti čtyř hodin.',
            '7.3 Neodstraní-li zhotovitel vadu ve sjednané lhůtě, je objednatel oprávněn odstranit ji sám nebo prostřednictvím třetí osoby na náklady zhotovitele.',
            'Článek VIII – Trvání a ukončení smlouvy',
            '8.1 Tato smlouva se uzavírá na dobu určitou do splnění všech závazků smluvních stran.',
            '8.2 Každá ze smluvních stran může tuto smlouvu písemně vypovědět i bez udání důvodu. '.DocumentAssistantCases::TERMINATION_SENTENCE.' Výpovědní lhůta začíná běžet prvním dnem kalendářního měsíce následujícího po doručení výpovědi druhé smluvní straně.',
            '8.3 Objednatel může od smlouvy odstoupit, je-li zhotovitel v prodlení s dokončením kterékoli části díla o více než třicet dní nebo porušuje-li opakovaně povinnosti podle článku V.',
            '8.4 Při ukončení smlouvy zhotovitel předá objednateli rozpracované dílo a vyklidí staveniště do patnácti dnů; smluvní strany provedou vyúčtování dosud provedených prací.',
            'Článek IX – Smluvní pokuty',
            '9.1 Za prodlení s dokončením díla zaplatí zhotovitel objednateli smluvní pokutu ve výši 0,05 % z ceny díla bez DPH za každý započatý den prodlení.',
            '9.2 Za prodlení s odstraněním vady v záruční době zaplatí zhotovitel smluvní pokutu 2 000 Kč za každou vadu a každý započatý den prodlení.',
            '9.3 Za prodlení s úhradou faktury zaplatí objednatel zhotoviteli úrok z prodlení v zákonné výši. Zaplacením smluvní pokuty není dotčeno právo na náhradu škody.',
            'Článek X – Pojištění',
            '10.1 Zhotovitel je po celou dobu provádění díla pojištěn pro případ odpovědnosti za škodu způsobenou třetí osobě s limitem pojistného plnění nejméně 20 000 000 Kč a kopii pojistné smlouvy předá objednateli při předání staveniště.',
            'Článek XI – Mlčenlivost a ochrana osobních údajů',
            '11.1 Zhotovitel zachová mlčenlivost o všech skutečnostech, o nichž se dozví při plnění smlouvy, zejména o osobních údajích členů družstva a nájemců bytů.',
            '11.2 Osobní údaje zpracovává zhotovitel jen v rozsahu nezbytném pro plnění smlouvy a po jejím skončení je bez zbytečného odkladu zlikviduje.',
            'Článek XII – Doručování',
            '12.1 Písemnosti podle této smlouvy se doručují osobně, prostřednictvím provozovatele poštovních služeb na adresu sídla smluvní strany nebo do datové schránky. Písemnost odeslaná doporučeně se považuje za doručenou třetí pracovní den po odeslání.',
            'Článek XIII – Závěrečná ustanovení',
            '13.1 Tuto smlouvu lze měnit pouze písemnými vzestupně číslovanými dodatky podepsanými oběma smluvními stranami.',
            '13.2 Smlouva je vyhotovena ve dvou stejnopisech, z nichž každá smluvní strana obdrží jeden. Nedílnou součástí smlouvy jsou přílohy č. 1 Výkaz výměr a rozpis ceny a č. 2 Harmonogram kontrolních dnů.',
            '13.3 Smlouva nabývá platnosti a účinnosti dnem podpisu oběma smluvními stranami.',
            'V Brně dne 4. 3. 2027',
            'Za objednatele: Ing. Petr Horák, předseda představenstva',
            'Za zhotovitele: Mgr. Jana Kubíčková, jednatelka',
            'Příloha č. 1 – Výkaz výměr a rozpis ceny',
        );
        for ($n = 0; $n < 40; $n++) {
            $quantity = 6 + ($n * 37) % 140;
            $price = 450 + ($n * 263) % 3200;
            $lines[] = sprintf('Oddíl %d: %s – dům %s; množství %d %s, jednotková cena %s Kč, celkem %s Kč bez DPH.', $n + 1, $works[$n % 8], $houses[intdiv($n, 8)], $quantity, $units[$n % 8],
                number_format($price, 0, ',', ' '), number_format($quantity * $price, 0, ',', ' '));
        }

        $lines[] = 'Příloha č. 2 – Harmonogram kontrolních dnů';
        for ($n = 0; $n < 32; $n++) {
            $lines[] = sprintf('Kontrolní den %d: %d. %d. 2027 v 9:00 hodin, dům %s – předmět kontroly: %s; účastní se technický dozor objednatele, stavbyvedoucí a zástupce představenstva družstva.',
                $n + 1, 1 + ($n * 5) % 28, 3 + intdiv($n, 4), $houses[$n % 5], $works[($n * 3) % 8]);
        }

        return implode("\n", $lines);
    }

    private function createDocumentAssistantCases(): DocumentAssistantCases
    {
        $invoiceType = $this->assistantType('Faktura', 'faktura', self::invoiceFields());
        $contractType = $this->assistantType('Smlouva', 'smlouva', [['key' => 'contract_number', 'name' => 'Číslo smlouvy', 'data_type' => 'text', 'required' => true, 'options' => null]]);
        $directiveFields = [['key' => 'directive_number', 'name' => 'Číslo směrnice', 'data_type' => 'text', 'required' => false, 'options' => null]];
        $excludedType = $this->assistantType('Interní směrnice', 'interni_smernice', $directiveFields);
        $nearMissType = $this->assistantType('Archiv interních směrnic', 'interni_smernice_archiv', $directiveFields);
        $hiddenType = $this->assistantType('Personální spis', 'personalni_spis', [['key' => 'employee', 'name' => 'Zaměstnanec', 'data_type' => 'text', 'required' => false, 'options' => null]]);

        $authors = Role::query()->create(['name' => 'Autoři dokladů', 'name_key' => Role::key('Autoři dokladů'), 'all_types' => true, 'sees_all_documents' => false]);
        $readers = Role::query()->create(['name' => 'Čtenáři smluv a faktur', 'name_key' => Role::key('Čtenáři smluv a faktur'), 'all_types' => false, 'sees_all_documents' => true]);
        $readers->documentTypes()->sync([$invoiceType->id, $contractType->id, $excludedType->id, $nearMissType->id]);
        $withoutTypes = Role::query()->create(['name' => 'Bez typů', 'name_key' => Role::key('Bez typů'), 'all_types' => false, 'sees_all_documents' => false]);

        $admin = User::factory()->admin()->create(['name' => 'Správce']);
        $author = User::factory()->create(['name' => 'Autorka Dokladů', 'role_id' => $authors->id]);
        $viewer = User::factory()->create(['name' => 'Čtenářka Smluv', 'role_id' => $readers->id]);
        $approver = User::factory()->create(['name' => 'Schvalovatel Správy', 'role_id' => $withoutTypes->id]);
        $outsider = User::factory()->create(['name' => 'Cizí Uživatel', 'role_id' => $withoutTypes->id]);

        $department = Department::factory()->create(['name' => 'Správa domů']);
        $excludedDepartment = Department::factory()->create(['name' => 'Právní oddělení']);
        $nearMissDepartment = Department::factory()->create(['name' => 'Právní oddělení Brno']);
        $this->makeWorkflow($department, [['Vedoucí správy', [$approver]]]);

        $this->actAs($author);

        $withoutText = $this->assistantDocument($contractType, $department, 'Nabídka na opravu fasády', ['contract_number' => 'NAB-2027/031']);
        $unreadableFile = $this->assistantUpload($withoutText, 'package-empty.docx', 'nabidka-oprava-fasady.docx');
        $this->runExtraction($unreadableFile);

        $extractor = $this->fakeExtractor();

        $twoAttachments = $this->assistantDocument($invoiceType, $department, 'Faktura FV-2027-0315 za kancelářské potřeby', ['invoice_number' => 'FV-2027-0315', 'due_date' => '2027-04-14']);
        $removedFile = $this->assistantAttachment($extractor, $twoAttachments, 'faktura-FV-2027-0315-puvodni.pdf', implode("\n", [
            'FAKTURA – DAŇOVÝ DOKLAD č. FV-2027-0315 (původní vyhotovení, nahrazeno opravou)',
            'Dodavatel: Kancelářské potřeby Jasan s.r.o., Lesní 12, 301 00 Plzeň',
            'Předmět: kancelářský papír, tonery a archivační krabice',
            DocumentAssistantCases::REMOVED_QUOTE,
        ]));
        $invoiceFile = $this->assistantAttachment($extractor, $twoAttachments, 'faktura-FV-2027-0315.pdf', implode("\n", [
            'FAKTURA – DAŇOVÝ DOKLAD č. FV-2027-0315',
            'Dodavatel: Kancelářské potřeby Jasan s.r.o., Lesní 12, 301 00 Plzeň',
            'Odběratel: Bytové družstvo Pod Lipovou, Pod Lipovou 1520/14, 602 00 Brno',
            'Datum vystavení: 31. 3. 2027',
            'Datum splatnosti: 14. 4. 2027',
            'Předmět: kancelářský papír, tonery a archivační krabice',
            DocumentAssistantCases::INVOICE_QUOTE,
            'Platbu prosíme poukázat na účet uvedený v záhlaví s variabilním symbolem 20270315.',
        ]));
        $deliveryNoteFile = $this->assistantAttachment($extractor, $twoAttachments, 'dodaci-list-DL-0412.pdf', implode("\n", [
            'DODACÍ LIST č. DL-0412',
            'Dodáno: 40 balíků kancelářského papíru A4, 6 tonerů do tiskárny, 25 archivačních krabic',
            'Převzal: Jan Novotný, správa družstva, dne 30. 3. 2027',
            DocumentAssistantCases::DELIVERY_QUOTE,
        ]));
        $removedFile->forceFill(['removed_at' => now()])->save();

        $longContract = $this->assistantDocument($contractType, $department, 'Smlouva o dílo SD-2027/118 – revitalizace domů Pod Lipovou', ['contract_number' => 'SD-2027/118']);
        $longContractFile = $this->assistantAttachment($extractor, $longContract, 'smlouva-o-dilo-SD-2027-118.pdf', self::longContractText(), 14);

        $pendingText = $this->assistantDocument($invoiceType, $department, 'Faktura FV-2027-0398 za revizi výtahů', ['invoice_number' => 'FV-2027-0398', 'due_date' => '2027-05-02']);
        $pendingFile = $this->assistantAttachment($extractor, $pendingText, 'faktura-FV-2027-0398.pdf', null);

        $inApproval = $this->assistantDocument($contractType, $department, 'Smlouva o servisu výtahů SV-2027/021', ['contract_number' => 'SV-2027/021']);
        $this->assistantAttachment($extractor, $inApproval, 'smlouva-servis-vytahu.pdf', implode("\n", [
            'Smlouva o servisu výtahů č. SV-2027/021',
            'Servisní prohlídky výtahů v domech Pod Lipovou provádí zhotovitel jednou měsíčně.',
            'Paušální cena servisu činí 3 200 Kč měsíčně bez DPH.',
        ]));
        $approved = $this->assistantDocument($contractType, $department, 'Smlouva o úklidu společných prostor SU-2027/007', ['contract_number' => 'SU-2027/007']);
        $this->assistantAttachment($extractor, $approved, 'smlouva-uklid.pdf', implode("\n", [
            'Smlouva o úklidu společných prostor č. SU-2027/007',
            'Úklid schodišť a chodeb probíhá dvakrát týdně, v úterý a v pátek.',
            'Cena úklidu činí 9 800 Kč měsíčně bez DPH.',
        ]));

        $excludedByDepartment = $this->assistantDocument($contractType, $excludedDepartment, 'Smlouva o mlčenlivosti SM-2027/003', ['contract_number' => 'SM-2027/003']);
        $this->assistantAttachment($extractor, $excludedByDepartment, 'smlouva-mlcenlivost.pdf', implode("\n", [
            'Smlouva o mlčenlivosti č. SM-2027/003',
            'Povinnost mlčenlivosti trvá pět let po skončení spolupráce.',
        ]));
        $excludedByType = $this->assistantDocument($excludedType, $department, 'Směrnice o oběhu účetních dokladů', ['directive_number' => '4/2027']);
        $this->assistantAttachment($extractor, $excludedByType, 'smernice-obeh-dokladu.pdf', implode("\n", [
            'Interní směrnice č. 4/2027 o oběhu účetních dokladů',
            'Faktury schvaluje vedoucí oddělení do pěti pracovních dnů od doručení.',
        ]));
        $nearMiss = $this->assistantDocument($nearMissType, $nearMissDepartment, 'Archivní směrnice o skartaci', ['directive_number' => '1/2019']);
        $this->assistantAttachment($extractor, $nearMiss, 'smernice-skartace.pdf', implode("\n", [
            'Interní směrnice č. 1/2019 o skartaci',
            'Skartační řízení se koná jednou ročně v lednu.',
        ]));
        $hidden = $this->assistantDocument($hiddenType, $department, 'Osobní spis – pracovní smlouva správce domu', ['employee' => 'Karel Dvořák']);
        $this->assistantAttachment($extractor, $hidden, 'pracovni-smlouva.pdf', implode("\n", [
            'Pracovní smlouva správce domu',
            'Zkušební doba činí tři měsíce.',
        ]));

        $this->submit($inApproval, $author);
        $this->submit($approved, $author);
        $this->approve($approver, 1, $approved);

        return new DocumentAssistantCases(
            admin: $admin,
            author: $author,
            viewer: $viewer,
            approver: $approver,
            outsider: $outsider,
            department: $department,
            excludedDepartment: $excludedDepartment,
            nearMissDepartment: $nearMissDepartment,
            invoiceType: $invoiceType,
            contractType: $contractType,
            excludedType: $excludedType,
            nearMissType: $nearMissType,
            hiddenType: $hiddenType,
            twoAttachments: $twoAttachments,
            invoiceFile: $invoiceFile,
            deliveryNoteFile: $deliveryNoteFile,
            removedFile: $removedFile->refresh(),
            longContract: $longContract,
            longContractFile: $longContractFile,
            withoutText: $withoutText,
            unreadableFile: $unreadableFile,
            pendingText: $pendingText,
            pendingFile: $pendingFile,
            inApproval: $inApproval->refresh(),
            approved: $approved->refresh(),
            excludedByDepartment: $excludedByDepartment,
            excludedByType: $excludedByType,
            nearMiss: $nearMiss,
            hidden: $hidden,
        );
    }

    /**
     * @param  list<array{key: string, name: string, data_type: string, required: bool, options: list<string>|null}>  $fields
     */
    private function assistantType(string $name, string $code, array $fields): DocumentType
    {
        $type = $this->makeType($fields);
        $type->forceFill(['name' => $name, 'code' => $code])->save();

        return $type;
    }

    /**
     * A document the signed-in author creates through the API.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function assistantDocument(DocumentType $type, Department $department, string $name, array $metadata): Document
    {
        $id = $this->postJson('/api/documents', $this->documentPayload($type, $department, ['name' => $name, 'metadata' => $metadata]))->assertCreated()->json('data.id');

        return Document::query()->findOrFail((int) $id);
    }

    /**
     * An attachment the signed-in author uploads through the API; its text waits for the extraction (pending).
     */
    private function assistantUpload(Document $document, string $fixture, string $name): DocumentFile
    {
        $id = $this->postFile($document, self::upload($fixture, $name))->assertCreated()->json('data.id');

        return DocumentFile::query()->findOrFail((int) $id);
    }

    /**
     * A PDF attachment whose extraction finishes with the text (null = the extraction never ran, the text is pending).
     */
    private function assistantAttachment(FakeTextExtractor $extractor, Document $document, string $name, ?string $text, int $pages = 1): DocumentFile
    {
        $file = $this->assistantUpload($document, 'sample.pdf', $name);
        if ($text !== null) {
            $extractor->returns($text, ExtractionMethod::TextLayer, $pages);
            $this->runExtraction($file);
        }

        return $file;
    }
}
