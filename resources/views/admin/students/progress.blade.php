<x-learner.profile-header :summary="$summary" />
<x-learner.progress-overview :summary="$summary" />

<div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
    <x-learner.weekly-trend :weeks="$summary->weeklyScores" class="xl:col-span-2" />
    <x-learner.rewards-shelf :rewards="$summary->rewards" />
</div>

<x-learner.subject-breakdown :subjects="$summary->subjectBreakdown" />

<div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
    <x-learner.recent-attempts :attempts="$summary->recentAttempts" />
    <x-learner.missions-list :missions="$summary->recentMissions" />
</div>
