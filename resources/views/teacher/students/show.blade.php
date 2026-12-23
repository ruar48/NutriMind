<x-layouts.app :title="$student->name">
    <x-page-header
        eyebrow="Learner"
        :title="$student->name"
        description="Progress in the subjects you teach this learner."
        :breadcrumbs="[['label' => 'Learners', 'url' => route('teacher.students.index')], ['label' => $student->name]]"
    >
        @if ($canGiveFeedback)
            <x-slot:actions>
                <x-button icon="message-circle" :href="route('teacher.feedback.create', ['student' => $student->getKey()])">Send feedback</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <div data-learner-progress class="contents">
        @include('teacher.students.progress')
    </div>

    @if ($canGiveFeedback)
        <x-section title="Your feedback" :description="trans_choice('You sent :count message to this learner|You sent :count messages to this learner', $feedbackCount)" icon="message-circle" color="grape">
            <x-slot:actions>
                @if ($feedbackCount > $feedback->count())
                    <x-button variant="ghost" size="sm" icon-trailing="arrow-right" :href="route('teacher.feedback.index', ['student' => $student->getKey()])">View all</x-button>
                @endif
                <x-button variant="soft" size="sm" icon="plus" :href="route('teacher.feedback.create', ['student' => $student->getKey()])">Send feedback</x-button>
            </x-slot:actions>

            @if ($feedback->isEmpty())
                <x-empty-state compact icon="message-circle" title="No feedback yet" description="Praise, encouragement and guidance you send appear here and in the Parent Portal." />
            @else
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    @foreach ($feedback as $item)
                        <x-monitoring.feedback-card :feedback="$item" :show-learner="false" :attempt-url="$item->quizAttempt ? $attemptUrl($item->quizAttempt) : null" />
                    @endforeach
                </div>
            @endif
        </x-section>
    @endif
</x-layouts.app>
