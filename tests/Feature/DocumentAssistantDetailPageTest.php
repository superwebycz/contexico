<?php

namespace Tests\Feature;

use App\Documents\DocumentAssistant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\Concerns\BuildsDocuments;
use Tests\TestCase;

/**
 * Milestone 25, part C: the document assistant in the detail of a document. The page is a thin client (P-1): the summary
 * button and the panel Otázky k dokladu exist only behind the capability of /api/me (layout documentAssistant) and the
 * "assistant" key of the document, every text comes from the language files (P-12) and is printed as text (x-text), the
 * conversation lives only in the Alpine state and a request that is no longer current is discarded. The behaviour in the
 * browser is covered by tests/e2e/document-assistant.spec.ts.
 */
class DocumentAssistantDetailPageTest extends TestCase
{
    use BuildsDocuments, RefreshDatabase;

    /**
     * The binding wording of the brief (C1–C4, refinements 3, 6 and 7) in both languages.
     */
    private const WORDING = [
        'cs' => [
            'ui.summarize' => 'Shrnout pomocí AI', 'ui.proposal' => 'Návrh AI', 'ui.save' => 'Uložit', 'ui.discard' => 'Zahodit',
            'ui.partial' => 'AI viděla jen část dokladu.', 'ui.title' => 'Otázky k dokladu',
            'ui.warning' => 'Odpověď AI může být chybná. Ověřte ji v dokladu.', 'ui.privacy' => 'Text dokladu se odešle AI modulu, který nastavil správce.',
            'ui.data_only' => 'AI uvidí jen údaje dokladu, ne text příloh.', 'ui.cancel' => 'Zrušit', 'ui.new_conversation' => 'Nový rozhovor',
            'ui.not_found' => 'V dokladu to není.', 'ui.not_found_part' => 'V části dokladu, kterou AI viděla, to není.',
            'ui.no_citation' => 'AI neuvedla místo v dokladu, které by šlo ověřit.', 'ui.document_data' => 'Údaje dokladu',
            'ui.leaves.cloud' => 'Zpracoval poskytovatel AI v cloudu.', 'ui.leaves.remote' => 'Zpracoval server mimo vaši síť.',
            'ui.leaves.local' => 'Zpracoval model ve vaší síti.', 'ui.leaves.fake' => 'Zpracoval testovací poskytovatel.',
            'ui.too_many' => 'Příliš mnoho dotazů na AI za minutu. Zkuste to za chvíli.',
            'errors.no_text' => 'Přílohy nemají čitelný text.', 'errors.text_pending' => 'Text příloh ještě není připravený.',
        ],
        'en' => [
            'ui.summarize' => 'Summarize with AI', 'ui.proposal' => 'AI proposal', 'ui.save' => 'Save', 'ui.discard' => 'Discard',
            'ui.partial' => 'The AI saw only part of the document.', 'ui.title' => 'Questions about the document',
            'ui.warning' => 'The AI answer may be wrong. Check it in the document.', 'ui.privacy' => 'The text of the document is sent to the AI module set up by the administrator.',
            'ui.data_only' => 'The AI will see only the document data, not the text of the attachments.', 'ui.cancel' => 'Cancel', 'ui.new_conversation' => 'New conversation',
            'ui.not_found' => 'It is not in the document.', 'ui.not_found_part' => 'It is not in the part of the document the AI saw.',
            'ui.no_citation' => 'The AI did not cite a place in the document that could be checked.', 'ui.document_data' => 'Document data',
            'ui.leaves.cloud' => 'Processed by a cloud AI provider.', 'ui.leaves.remote' => 'Processed by a server outside your network.',
            'ui.leaves.local' => 'Processed by a model in your network.', 'ui.leaves.fake' => 'Processed by the test provider.',
            'ui.too_many' => 'Too many AI requests per minute. Try again in a moment.',
            'errors.no_text' => 'The attachments have no readable text.', 'errors.text_pending' => 'The text of the attachments is not ready yet.',
        ],
    ];

    private function detail(?User $user = null): string
    {
        $user ??= User::factory()->create();

        return (string) $this->actingAs($user)->get('/documents/'.$this->makeDocument($user)->id)->assertOk()->getContent();
    }

    private static function script(string $html): string
    {
        $start = (int) strpos($html, 'function documentDetail(id)');

        return substr($html, $start, (int) strpos($html, 'function documentRelated(') - $start);
    }

    private static function squeezed(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', $html);
    }

    /**
     * A constant of the script printed by @js (JSON.parse('…') with hex escapes), decoded.
     *
     * @return array<string, mixed>
     */
    private static function constant(string $script, string $name): array
    {
        preg_match('/const '.$name.' = JSON\.parse\(\'(.*?)\'\);/s', $script, $match);
        $json = json_decode('"'.($match[1] ?? '').'"');

        return (array) json_decode(is_string($json) ? $json : '', true);
    }

    public function test_nothing_is_shown_without_the_capability_of_me_and_the_assistant_key_of_the_document(): void
    {
        $html = $this->detail();
        $script = self::script($html);

        $this->assertStringContainsString('<div class="form-panel" id="document-summary" x-show="doc.summary || canSummarize" x-cloak>', $html, 'Without a summary the panel shows only with the button.');
        $this->assertStringContainsString('<p x-show="doc.summary" x-text="doc.summary"></p>', $html);
        $this->assertMatchesRegularExpression('~<template x-if="canSummarize">\s*<div class="summary-assistant" id="document-summary-assistant">~', $html, 'The button is not even in the page without the capability.');
        $this->assertMatchesRegularExpression('~<template x-if="canAsk">\s*<section class="form-panel" id="document-assistant" aria-labelledby="document-assistant-title">~', $html);
        $this->assertSame(1, substr_count($html, 'id="document-summary-propose"'));
        $this->assertSame(1, substr_count($html, 'id="document-assistant"'));

        $this->assertStringContainsString("const state = this.doc ? this.doc.assistant : null;\n                return this.documentAssistant === true && state && state.reason !== 'excluded' ? state : null;", $script, 'The capability of /api/me (layout) and the key of the document, never the module itself (P-1).');
        $this->assertStringContainsString('get canSummarize() { return !!this.ai && this.ai.summary === true; },', $script);
        $this->assertStringContainsString('get canAsk() { return !!this.ai && this.ai.questions === true; },', $script);
        $this->assertStringContainsString('if (!this.canSummarize || this.aiReason !== null || this.summaryAi.busy || this.summaryAi.saving) return;', $script, 'No request without the right state.');
        $this->assertStringContainsString("if (!this.canAsk || question === '' || this.chat.busy) return;", $script);
        $this->assertSame(1, substr_count($script, "'/summary-proposal'"), 'The proposal is asked for only by the click.');
        $this->assertSame(1, substr_count($script, "'/questions'"), 'A question is sent only by the click.');
        $this->assertStringNotContainsString('/modules', $script, 'The page never asks the modules.');
        $this->assertStringContainsString('documentAssistant: false', (string) file_get_contents(resource_path('views/layouts/app.blade.php')), 'Off until /api/me says otherwise.');
    }

    public function test_the_summary_button_explains_the_reason_and_the_proposal_is_saved_by_a_click_without_a_confirmation(): void
    {
        $html = self::squeezed($this->detail());
        $script = self::script($html);

        $this->assertStringContainsString(':disabled="summaryAi.busy || summaryAi.saving || aiReason !== null" :aria-describedby="aiReason !== null ? \'document-summary-reason\' : null" @click="proposeSummary()">', $html);
        $this->assertStringContainsString('<div class="hint" id="document-summary-reason" x-show="aiReason !== null" x-text="aiReasonText" x-cloak></div>', $html, 'The reason is visible text, not only a disabled button.');
        $this->assertStringContainsString('<div class="hint" id="document-summary-working" x-show="summaryAi.busy" x-cloak>AI připravuje návrh shrnutí…</div> <div class="visually-hidden" id="document-summary-status" role="status" x-text="summaryAi.status"></div>', $html, 'A live region always in the page announces the progress, the proposal and the saving.');
        $this->assertStringContainsString('<h4 class="ai-proposal-title" id="document-summary-proposal-title" tabindex="-1">', $html, 'The focus can move to the proposal.');
        $this->assertSame(['no_text' => 'Přílohy nemají čitelný text.', 'text_pending' => 'Text příloh ještě není připravený.'], self::constant($script, 't')['aiReasons'] ?? null);
        $this->assertStringContainsString('<div class="ai-proposal-text" id="document-summary-proposal-text" x-text="summaryAi.proposal ? summaryAi.proposal.summary : \'\'"></div>', $html);
        $this->assertStringContainsString('<div class="hint ai-note" id="document-summary-partial" x-show="summaryAi.proposal && !summaryAi.proposal.complete">AI viděla jen část dokladu.</div>', $html);
        $this->assertStringContainsString('x-text="leavesText(summaryAi.proposal)"', $html);
        $this->assertStringContainsString("const r = await dms.request('PUT', '/documents/' + id + '/summary', {summary: proposal.summary});", $script);
        $this->assertStringContainsString("window.dispatchEvent(new CustomEvent('document-summary-changed'));", $script);
        $this->assertStringContainsString('@document-summary-changed.window="reload()"', $html, 'The history shows the saved summary at once.');
        $start = (int) strpos($script, 'get ai()');
        $assistant = substr($script, $start, (int) strpos($script, 'async refreshAssistant()') - $start);
        $this->assertStringContainsString('async saveSummary()', $assistant);
        $this->assertStringNotContainsString('dms.confirm', $assistant, 'Saving over a summary asks no confirmation (the count of DocumentDetailAppearanceTest stays 20).');
        $this->assertSame(1, substr_count($html, '<p x-show="doc.summary"'), 'One paragraph in the panel: the scenarios read #document-summary p.');
        $this->assertSame(1, substr_count(substr($html, (int) strpos($html, 'id="document-summary"'), (int) strpos($html, 'id="document-metadata"') - (int) strpos($html, 'id="document-summary"')), '<p'));
    }

    public function test_the_questions_panel_keeps_the_conversation_only_in_the_page_and_discards_requests_that_are_no_longer_current(): void
    {
        $html = self::squeezed($this->detail());
        $script = self::script($html);

        $this->assertStringContainsString('<textarea id="document-assistant-question" rows="2" maxlength="'.DocumentAssistant::MAX_QUESTION.'" autocomplete="off" x-model="chat.question"', $html);
        $this->assertStringContainsString('@keydown.enter="questionKey($event)"', $html);
        $this->assertStringContainsString('if (event.shiftKey || event.isComposing) return;', $script, 'Shift+Enter starts a new line.');
        $this->assertSame(['history' => 3, 'answer' => 1000], self::constant($script, 'aiLimits'));
        $this->assertSame([3, 1000], [DocumentAssistant::MAX_HISTORY, DocumentAssistant::MAX_HISTORY_ANSWER], 'The bounds of refinement 4 that the API checks.');
        $this->assertStringContainsString('return this.chat.exchanges.slice(-aiLimits.history).map(exchange => ({question: exchange.question, answer: Array.from(exchange.answer).slice(0, aiLimits.answer).join(\'\')}));', $script, 'At most 3 exchanges, answers cut by characters to what the API accepts.');
        $this->assertStringContainsString("const r = await dms.request('POST', '/documents/' + id + '/questions', {question, history}, controller.signal);", $script, 'The question and the history go in the body.');
        $this->assertStringContainsString('if (token !== askToken) return;', $script, 'A late answer is discarded.');
        $this->assertStringContainsString('stopQuestion() { askToken++; if (askAbort) askAbort.abort(); askAbort = null; },', $script, 'Cancel and New conversation stop the wait of the browser and invalidate the request.');
        $this->assertStringContainsString('newConversation() { const draft = this.chat.question; this.stopQuestion(); this.chat = freshChat(); this.chat.question = draft;', $script, 'New conversation clears the history, not the question being typed.');
        $this->assertStringContainsString('<div id="document-assistant-live" aria-live="polite"> <ol class="ai-exchanges" id="document-assistant-exchanges"', $html, 'The live region is in the page before the first question; the list inside it is shown later.');
        $live = substr($html, (int) strpos($html, 'id="document-assistant-live"'), (int) strpos($html, 'id="document-assistant-error"') - (int) strpos($html, 'id="document-assistant-live"'));
        $this->assertSame([1, 0, 0], [substr_count($live, 'aria-live'), substr_count($live, 'role="status"'), substr_count($live, 'role="alert"')], 'One live region for the conversation, none nested in it.');
        $this->assertStringContainsString('<div class="hint" id="document-assistant-working"><svg', $html);
        $this->assertStringContainsString('if (fromSend) this.focusQuestion();', $script, 'Odeslat from the keyboard leaves the focus in the field.');
        $this->assertStringContainsString('let askToken = 0, askAbort = null, summaryToken = 0, exchangeKey = 0;', $script, 'The controller lives outside the reactive state.');
        foreach (['localStorage', 'sessionStorage', 'dmsNav', 'history.replaceState', 'history.pushState', 'document.cookie', 'location.hash'] as $storage) {
            $this->assertStringNotContainsString($storage, $script, "The conversation never goes to $storage.");
        }
        $this->assertStringContainsString('async request(method, path, body, signal) {', (string) file_get_contents(resource_path('views/layouts/base.blade.php')), 'dms.request can be cancelled.');
    }

    public function test_answers_citations_and_errors_are_printed_as_text_from_the_language_files(): void
    {
        $html = self::squeezed($this->detail());
        $script = self::script($html);

        $this->assertStringNotContainsString('x-html', $html);
        foreach (['x-text="exchange.question"', 'x-text="exchange.answer"', 'x-text="exchange.complete ? t.ai.not_found : t.ai.not_found_part"', 'x-text="citationLabel(citation)"', 'x-text="chat.pending"', 'x-text="chat.error"', 'x-text="summaryAi.error"', 'x-text="leavesText(exchange)"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('x-show="exchange.found && exchange.citations.length === 0">AI neuvedla místo v dokladu, které by šlo ověřit.</div>', $html);
        $this->assertStringContainsString('x-show="exchange.found && !exchange.complete">AI viděla jen část dokladu.</div>', $html);
        $this->assertStringContainsString('<template x-if="citationFile(citation)"> <button type="button" class="chip ai-citation"', $html, 'Only an attachment of the document is a link to the preview.');
        $this->assertStringContainsString('return citation.file_id === null || !this.doc ? null : this.doc.files.find(file => file.id === citation.file_id) || null;', $script);
        $this->assertStringContainsString('this.selectPreview(file.id);', $script, 'A citation opens the existing preview.');
        $this->assertStringContainsString("panel.scrollIntoView({block: 'nearest'})", $script);
        $this->assertStringContainsString('if (r.status === 429) return t.ai.too_many;', $script);
        $this->assertStringContainsString("if (failure && failure.code === 'excluded') { this.hideAssistant(); return ''; }", $script, '422 excluded hides the panel and the button.');
        $this->assertStringContainsString("if (failure && typeof failure.message === 'string' && failure.message !== '') return failure.message;", $script, 'Other errors show the text of the core.');
        $texts = self::constant($script, 't');
        $this->assertSame('AI modul vrátil chybu. Zkuste to později.', $texts['aiFailed'] ?? null, 'A failure without a message of the core shows a text of the core.');
        $this->assertSame(trans('dms.documents.document_assistant.ui', [], 'cs'), $texts['ai'] ?? null, 'Every text of the panel reaches the script.');
        $this->assertStringContainsString('<div class="ai-notice" id="document-assistant-warning">', $html);
        foreach (['Otázky k dokladu', 'Odpověď AI může být chybná. Ověřte ji v dokladu.', 'Text dokladu se odešle AI modulu, který nastavil správce.', 'AI uvidí jen údaje dokladu, ne text příloh.', 'Nový rozhovor', 'Shrnout pomocí AI', 'Návrh AI'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_texts_exist_in_czech_and_english_with_the_same_keys_and_the_agreed_wording(): void
    {
        $czech = Arr::dot((array) trans('dms.documents.document_assistant', [], 'cs'));
        $english = Arr::dot((array) trans('dms.documents.document_assistant', [], 'en'));
        $this->assertSame(array_keys($czech), array_keys($english));
        foreach (self::WORDING as $locale => $texts) {
            foreach ($texts as $key => $text) {
                $this->assertSame($text, trans("dms.documents.document_assistant.$key", [], $locale), "$locale $key");
            }
        }

        $user = User::factory()->create(['locale' => 'en']);
        $html = self::squeezed($this->detail($user));
        foreach (['Questions about the document', 'The AI answer may be wrong. Check it in the document.', 'Summarize with AI', 'AI proposal', 'New conversation', 'Enter sends the question, Shift+Enter starts a new line. At most 500 characters.'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame('Too many AI requests per minute. Try again in a moment.', self::constant(self::script($html), 't')['ai']['too_many'] ?? null);
        foreach (['Otázky k dokladu', 'Shrnout pomocí AI', 'Nový rozhovor'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }
}
