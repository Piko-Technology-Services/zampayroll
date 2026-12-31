{{-- 1 Pay · 2 Check · 3 Done. $step = 1, 2 or 3 --}}
<ol class="zs-steps" aria-label="Steps">
    @foreach(['Pay', 'Check', 'Done'] as $i => $label)
        @php $n = $i + 1; $cls = $n < $step ? 'done' : ($n === $step ? 'on' : ''); @endphp
        <li class="{{ $cls }}" @if($n === $step) aria-current="step" @endif>
            <span class="dot">@if($n < $step)<i class="bi bi-check-lg"></i>@else{{ $n }}@endif</span>{{ $label }}
        </li>
        @if($n < 3)<li class="bar" aria-hidden="true"></li>@endif
    @endforeach
</ol>
