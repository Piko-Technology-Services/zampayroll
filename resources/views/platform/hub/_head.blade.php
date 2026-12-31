<div class="pr-head">
    <div><h1>Partner hub</h1><p>What everyone sees at <a href="{{ route('hub.training') }}" target="_blank">/partners/training</a> and <a href="{{ route('hub.events') }}" target="_blank">/partners/events</a>.</p></div>
    <div class="pr-head-actions">
        <a class="pp-btn pp-btn-ghost" href="{{ route('hub.training') }}" target="_blank"><i class="bi bi-box-arrow-up-right"></i> View public page</a>
        <a class="pp-btn pp-btn-ghost" href="{{ route('platform.hub.events.create') }}"><i class="bi bi-calendar-plus"></i> New event</a>
        <a class="pp-btn pp-btn-primary" href="{{ route('platform.hub.materials.create') }}"><i class="bi bi-plus-lg"></i> New material</a>
    </div>
</div>
@include('platform.hub._tabs')
