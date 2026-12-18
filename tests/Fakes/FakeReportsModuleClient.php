<?php

namespace Tests\Fakes;

use App\Models\Module;
use App\Webhooks\AddressGuard;
use App\Webhooks\ModuleClient;

/**
 * A module of reports answering from a script (milestone 20): the reports it offers and the pages of a result, or an
 * error of the module client. Records every question.
 */
class FakeReportsModuleClient extends ModuleClient
{
    /**
     * @var array{ok: true, data: array<mixed>}|array{ok: false, error: string}
     */
    public array $offered = ['ok' => true, 'data' => ['reports' => [['key' => 'overdue_invoices', 'configured' => true], ['key' => 'documents_created', 'configured' => true], ['key' => 'approvals_by_person', 'configured' => true]]]];

    /**
     * @var callable(array<string, mixed>): (array{ok: true, data: array<mixed>}|array{ok: false, error: string})|null
     */
    public $result = null;

    /**
     * @var list<array{path: string, question: array<string, mixed>, settings: array<string, mixed>, seconds: int|float|null}>
     */
    public array $questions = [];

    /**
     * Microseconds the module takes to say which reports it offers.
     */
    public int $offeredDelay = 0;

    public function __construct()
    {
        parent::__construct(app(AddressGuard::class));
    }

    public function reports(Module $module, array $settings): array
    {
        $this->questions[] = ['path' => '/reports', 'question' => [], 'settings' => $settings, 'seconds' => null];
        usleep($this->offeredDelay);

        return $this->offered;
    }

    public function reportResult(Module $module, array $question, array $settings, int|float|null $seconds = null): array
    {
        $question = (array) json_decode((string) json_encode($question), true);
        $this->questions[] = ['path' => '/reports/result', 'question' => $question, 'settings' => $settings, 'seconds' => $seconds];

        return $this->result === null ? ['ok' => false, 'error' => 'module_unreachable'] : ($this->result)($question);
    }
}
