{{--
    How learners answered a mission's checkpoint questions in the game (MissionProgressReport::checkpointQuestions()):
    each question's share of wrong answers and, folded away, who missed it and what they chose.
    Props: questions (rows).
--}}
@props([
    'questions' => [],
])

<x-section title="Checkpoint answers" description="How learners answered each checkpoint question in the game" icon="crosshair" color="berry" {{ $attributes }}>
    @if ($questions === [])
        <x-empty-state
            compact
            icon="circle-check"
            title="No checkpoint answers yet"
            description="Answers show up here once learners finish a checkpoint of this mission and the game syncs."
        />
    @else
        <ol class="flex flex-col gap-3">
            @foreach ($questions as $row)
                @php
                    $missed = $row['answered'] - $row['correct'];
                @endphp
                <li class="rounded-2xl p-4 ring-1 ring-ink-900/8 ring-inset dark:ring-white/10" data-checkpoint-question="{{ $row['questionKey'] }}">
                    <div class="flex items-start gap-3">
                        <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-berry-50 font-display text-sm font-bold text-berry-700 dark:bg-berry-400/10 dark:text-berry-300" aria-hidden="true">{{ $loop->iteration }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-ink-900 wrap-break-word dark:text-ink-50">
                                {{ $row['questionText'] !== null ? \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($row['questionText']), 200) : 'Question '.$row['questionKey'] }}
                            </p>
                            <div class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-500 dark:text-ink-400">
                                <span>Checkpoint {{ $row['checkpoint'] }}</span>
                                @if ($row['correctAnswer'] !== null)
                                    <span aria-hidden="true">·</span>
                                    <span>Correct answer: <span class="font-semibold text-ink-900 dark:text-white">“{{ \Illuminate\Support\Str::limit($row['correctAnswer'], 80) }}”</span></span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <x-progress
                        class="mt-3"
                        :value="$row['missRate']"
                        color="berry"
                        size="sm"
                        label="Missed by"
                        show-value
                        :value-text="number_format($row['missRate'], 1).'% · '.$missed.' of '.$row['answered'].' learners'"
                    />

                    @if ($row['misses'] !== [])
                        <details class="mt-3 text-xs text-ink-600 dark:text-ink-300">
                            <summary class="cursor-pointer font-semibold text-ink-900 dark:text-white">{{ trans_choice(':count learner missed this|:count learners missed this', $missed) }}</summary>
                            <ul class="mt-2 flex flex-col gap-1">
                                @foreach ($row['misses'] as $miss)
                                    <li data-checkpoint-miss="{{ $miss['student']->getKey() }}">
                                        <a href="{{ route('teacher.students.show', $miss['student']) }}" class="font-medium hover:text-leaf-700 hover:underline dark:hover:text-leaf-300">{{ $miss['student']->name }}</a>
                                        @if ($miss['selectedAnswer'] !== null)
                                            chose “{{ \Illuminate\Support\Str::limit($miss['selectedAnswer'], 80) }}”
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</x-section>
