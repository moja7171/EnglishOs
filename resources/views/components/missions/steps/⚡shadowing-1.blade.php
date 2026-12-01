<?php

use App\Livewire\Concerns\DailyListenStep;
use App\Services\ListeningShadowLines;
use Livewire\Component;

/**
 * Shadowing on Day 1: lines from Day 1's Listening audio, each played on
 * its own and said back (see ListeningShadowLines and the step added in
 * Mission::withShadowSteps()). Same screens as Listen Again.
 */
new class extends Component
{
    use DailyListenStep;

    /**
     * @return list<string>
     */
    public function shadowLines(): array
    {
        return array_column(app(ListeningShadowLines::class)->forDay($this->run->mission, 1), 'text');
    }

    /**
     * @return list<array{start: float, end: float}>
     */
    public function shadowTimestamps(): array
    {
        return array_map(fn (array $line) => ['start' => $line['start'], 'end' => $line['end']], app(ListeningShadowLines::class)->forDay($this->run->mission, 1));
    }

    public function stepKind(): string
    {
        return 'Shadowing';
    }

    /** The talk was just heard in Listening: straight to the lines. */
    public function listensFirst(): bool
    {
        return false;
    }

    protected function phaseKey(): string
    {
        return 'shadowing_1';
    }
};
?>

@include('components.missions.steps.partials.daily-listen-view')
