<?php

namespace App\Classification;

use App\Enums\ConditionOperator;
use App\Enums\ConditionSource;
use App\Models\ClassificationRule;
use App\Models\ClassificationRuleCondition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Evaluates the classification rules in priority order (lower number first, then id). A rule matches
 * when every condition holds; the first matching rule wins. A rule whose type, department or user is
 * not active is skipped with a reason; a regular expression error skips the rule for this item only.
 */
class RuleEngine
{
    public const MATCHED = 'matched';

    public const NOT_MATCHED = 'not_matched';

    public const SKIPPED = 'skipped';

    public const ERROR = 'error';

    /**
     * Rules loaded once per instance (one request or one job), so a recompute does not reload them per item.
     *
     * @var Collection<int, ClassificationRule>|null
     */
    private ?Collection $rules = null;

    /**
     * @return Collection<int, ClassificationRule>
     */
    public static function rules(): Collection
    {
        return ClassificationRule::query()->with(['conditions', 'documentType:id,name,active,version', 'department:id,name,active', 'assignee:id,name,active'])->orderBy('priority')->orderBy('id')->get();
    }

    /**
     * Why a rule cannot be used right now, or null.
     */
    public static function skipReason(ClassificationRule $rule): ?string
    {
        return match (true) {
            ! $rule->enabled => 'disabled',
            ! $rule->documentType->active => 'inactive_type',
            $rule->department_id !== null && ($rule->department === null || ! $rule->department->active) => 'inactive_department',
            $rule->assign_to_user_id !== null && $rule->assignee === null => 'missing_user',
            $rule->assign_to_user_id !== null && ! $rule->assignee->active => 'inactive_user',
            default => null,
        };
    }

    /**
     * @param  bool  $record  update the statistics of the winner and the error flags (not for the test tool)
     * @return array{winner: ClassificationRule|null, results: list<array{rule: ClassificationRule, result: string, reason: string|null}>}
     */
    public function evaluate(RuleSubject $subject, bool $record = false): array
    {
        $name = new RuleText($subject->filename);
        $body = null;
        $loadBody = function () use ($subject, &$body): ?RuleText {
            return $body ??= RuleText::limited($subject->text);
        };
        $winner = null;
        $results = [];

        $this->rules ??= self::rules();

        foreach ($this->rules as $rule) {
            $reason = self::skipReason($rule);
            $result = $reason !== null ? self::SKIPPED : $this->matches($rule, $name, $loadBody, $subject);
            $results[] = ['rule' => $rule, 'result' => $result, 'reason' => $reason];

            if ($result === self::MATCHED && $winner === null) {
                $winner = $rule;
            }

            if ($record && $result === self::ERROR) {
                $rule->forceFill(['last_error' => 'regex_error', 'last_error_at' => Carbon::now()])->save();
            }
        }

        if ($record && $winner !== null) {
            ClassificationRule::query()->whereKey($winner->id)->increment('matched_count', 1, ['last_matched_at' => Carbon::now()]);
        }

        return ['winner' => $winner, 'results' => $results];
    }

    /**
     * @param  callable(): ?RuleText  $body  the item text, normalized only when a text condition needs it
     */
    private function matches(ClassificationRule $rule, RuleText $name, callable $body, RuleSubject $subject): string
    {
        if ($rule->conditions->isEmpty()) {
            return self::NOT_MATCHED;
        }

        foreach ($rule->conditions as $condition) {
            $holds = match ($condition->source) {
                ConditionSource::Filename => $this->holds($condition, $name),
                ConditionSource::Text => $this->holds($condition, $body()),
                ConditionSource::Subject => $this->holds($condition, $subject->subject),
                ConditionSource::Sender => $this->holdsSender($condition, $subject),
                ConditionSource::MailAccount => $this->holdsMailbox($condition, $subject),
            };

            if ($holds === null) {
                return self::ERROR;
            }

            if (! $holds) {
                return self::NOT_MATCHED;
            }
        }

        return self::MATCHED;
    }

    /**
     * Null on an evaluation error. A text condition on an item without text does not hold; negated it holds.
     */
    private function holds(ClassificationRuleCondition $condition, ?RuleText $subject): ?bool
    {
        if ($subject === null) {
            return $condition->negate;
        }

        $found = match ($condition->operator) {
            ConditionOperator::ContainsAny => collect(RuleText::expressions($condition->value))->contains(fn (string $e) => $subject->contains($e)),
            ConditionOperator::ContainsAll => ($all = collect(RuleText::expressions($condition->value)))->isNotEmpty() && $all->every(fn (string $e) => $subject->contains($e)),
            ConditionOperator::Regex => $this->regex($condition->value, $subject),
        };

        return $found === null ? null : $found !== $condition->negate;
    }

    /**
     * A condition on the sender (milestone 30, refinement 8): an expression with "@" only in the address, with the
     * bounds of an address (RuleText::containsAddress), never in the name, so a forged name with another address does
     * not hold; an expression without "@" as words in the name or in the address; a regular expression over
     * "Name <address>". An item without a sender is treated like an item without text (refinement 9, H8).
     */
    private function holdsSender(ClassificationRuleCondition $condition, RuleSubject $subject): ?bool
    {
        $name = $subject->senderName;
        $address = $subject->senderAddress;

        return $this->holdsIn($condition, $subject->senderLine === null ? [] : [$subject->senderLine], fn (string $expression): bool => str_contains($expression, '@')
            ? $address !== null && $address->containsAddress($expression)
            : ($name !== null && $name->contains($expression)) || ($address !== null && $address->contains($expression)));
    }

    /**
     * A condition on the mailbox (milestone 30, refinement 9): an expression is found in the name of the mailbox or in
     * its user name, a regular expression matches either. An item without a mailbox is treated like an item without text.
     */
    private function holdsMailbox(ClassificationRuleCondition $condition, RuleSubject $subject): ?bool
    {
        $texts = array_values(array_filter([$subject->mailboxName, $subject->mailboxUsername]));

        return $this->holdsIn($condition, $texts, fn (string $expression): bool => collect($texts)->contains(fn (RuleText $text) => $text->contains($expression)));
    }

    /**
     * A condition over the texts of one source of a message: $contains finds one expression in the source, a regular
     * expression is tried on each text. Without any text the item does not have the source: the condition does not
     * hold, negated it holds. Null on an evaluation error.
     *
     * @param  list<RuleText>  $texts
     * @param  callable(string): bool  $contains
     */
    private function holdsIn(ClassificationRuleCondition $condition, array $texts, callable $contains): ?bool
    {
        if ($texts === []) {
            return $condition->negate;
        }

        $found = match ($condition->operator) {
            ConditionOperator::ContainsAny => collect(RuleText::expressions($condition->value))->contains(fn (string $e) => $contains($e)),
            ConditionOperator::ContainsAll => ($all = collect(RuleText::expressions($condition->value)))->isNotEmpty() && $all->every(fn (string $e) => $contains($e)),
            ConditionOperator::Regex => $this->regexIn($condition->value, $texts),
        };

        return $found === null ? null : $found !== $condition->negate;
    }

    /**
     * Whether a regular expression matches any of the texts; null on an evaluation error.
     *
     * @param  list<RuleText>  $texts
     */
    private function regexIn(string $pattern, array $texts): ?bool
    {
        foreach ($texts as $text) {
            $match = $this->regex($pattern, $text);

            if ($match !== false) {
                return $match;
            }
        }

        return false;
    }

    private function regex(string $pattern, RuleText $subject): ?bool
    {
        $match = SafeRegex::match($pattern, $subject->spaced);

        return $match['error'] ? null : $match['matched'];
    }
}
