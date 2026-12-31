@if(session('hub_ok'))<div class="hub-alert ok" role="status">{{ session('hub_ok') }}</div>@endif
@if(session('hub_err'))<div class="hub-alert err" role="alert">{{ session('hub_err') }}</div>@endif
@if($errors->any())<div class="hub-alert err" role="alert">{{ $errors->first() }}</div>@endif
