{{-- Simple / Advanced switch. The choice is remembered for this person. --}}
@php $isSimple = \App\Support\PayrollMode::isSimple(auth()->user()); @endphp
@once
<style>
.zs-mode { display:inline-flex; background:#F3F6F2; border:1px solid #DCE5DE; border-radius:999px; padding:3px; }
.zs-mode button { border:0; background:transparent; border-radius:999px; padding:7px 14px; min-height:38px; font-weight:600; font-size:.85rem; color:#45524A; cursor:pointer; }
.zs-mode button[aria-pressed="true"] { background:#0A3B22; color:#fff; }
</style>
@endonce
<form method="POST" action="{{ route('payroll.mode') }}" class="zs-mode" role="group" aria-label="Payroll view" @isset($style) style="{{ $style }}" @endisset>
    @csrf
    <input type="hidden" name="back" value="{{ $back ?? url()->full() }}">
    <button type="submit" name="mode" value="simple" aria-pressed="{{ $isSimple ? 'true' : 'false' }}">Simple</button>
    <button type="submit" name="mode" value="advanced" aria-pressed="{{ $isSimple ? 'false' : 'true' }}">Advanced</button>
</form>
