<?php

use App\Livewire\Concerns\DailyListenStep;
use App\Services\ListeningShadowLines;
use Livewire\Component;

/**
 * Shadowing on Day 4: lines from Day 1's Listening audio, each played on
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
        return array_column(app(ListeningShadowLines::class)->forDay($this->run->mission, 4), 'text');
    }

    /**
     * @return list<array{start: float, end: float}>
     */
    public function shadowTimestamps(): array
    {
        return array_map(fn (array $line) => ['start' => $line['start'], 'end' => $line['end']], app(ListeningShadowLines::class)->forDay($this->run->mission, 4));
    }

    public function stepKind(): string
    {
        return 'Shadowing';
    }

    protected function phaseKey(): string
    {
        return 'shadowing_4';
    }
};
?>

@include('components.missions.steps.partials.daily-listen-view')
