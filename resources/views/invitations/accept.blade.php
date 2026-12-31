@extends('layouts.auth')

@section('title', 'Accept invitation')
@section('subtitle', isset($invitation) && $invitation ? $invitation->company->name : 'Team invitation')

@section('content')

    @if($invalid ?? false)

        <div class="text-center py-3">
            <i class="bi bi-x-circle text-danger" style="font-size:42px;"></i>
            <h1 class="h4 mt-3 mb-2">This invitation is no longer valid</h1>
            <p class="text-muted mb-4">
                The link may have expired, been used already, or been cancelled.
                Please ask your company administrator to send you a new invitation.
            </p>
            <a href="{{ route('login') }}" class="btn btn-outline-dark">Go to sign in</a>
        </div>

    @elseif($otherCompany ?? false)

        <div class="text-center py-3">
            <i class="bi bi-buildings text-warning" style="font-size:42px;"></i>
            <h1 class="h4 mt-3 mb-2">This email already belongs to another company</h1>
            <p class="text-muted mb-4">
                <strong>{{ $invitation->email }}</strong> already has a ZamPayroll account with a different company,
                so it can't be added to <strong>{{ $invitation->company->name }}</strong> automatically.
                Please ask your administrator to invite a different email address, or contact ZamPayroll support.
            </p>
            <a href="{{ route('login') }}" class="btn btn-outline-dark">Go to sign in</a>
        </div>

    @elseif($wrongAccount ?? false)

        <div class="text-center py-3">
            <i class="bi bi-exclamation-triangle text-warning" style="font-size:42px;"></i>
            <h1 class="h4 mt-3 mb-2">You're signed in with a different account</h1>
            <p class="text-muted mb-4">
                You're signed in as <strong>{{ auth()->user()->email }}</strong>, but this invitation was sent to
                <strong>{{ $invitation->email }}</strong>. Sign out, then open the invitation link again.
            </p>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button class="btn btn-outline-dark">Sign out</button>
            </form>
        </div>

    @else

        <div class="mb-4">
            <h1 class="mb-1">Join {{ $invitation->company->name }}</h1>
            <p class="text-muted mb-0">
                You've been invited as <strong>{{ $invitableRoles[$invitation->role] ?? ucfirst(str_replace('_', ' ', $invitation->role)) }}</strong>.
                @if($isNewUser) Set up your account below. @else Confirm to add this access to your account. @endif
            </p>
        </div>

        @if ($errors->any())
            <div class="alert alert-danger small">
                <ul class="mb-0 ps-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if(! $isNewUser && ! auth()->check())

            <div class="alert alert-info small">
                You already have a ZamPayroll account with <strong>{{ $invitation->email }}</strong>.
                Sign in first and we'll bring you straight back here to accept.
            </div>
            <a href="{{ route('login', ['email' => $invitation->email]) }}" class="btn btn-primary w-100">
                <i class="bi bi-box-arrow-in-right"></i> Sign in to accept
            </a>

        @else

            <form method="POST" action="{{ route('invitations.complete', $token) }}" novalidate>
                @csrf
                <input type="hidden" name="is_new_user" value="{{ $isNewUser ? '1' : '0' }}">

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Email address</label>
                    <input type="email" class="form-control" value="{{ $invitation->email }}" disabled>
                </div>

                @if($isNewUser)
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted" for="name">Full name</label>
                        <input type="text" name="name" id="name" class="form-control @error('name') is-invalid @enderror"
                               value="{{ old('name') }}" required autocomplete="name">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted" for="password">Choose a password</label>
                        <input type="password" name="password" id="password" class="form-control @error('password') is-invalid @enderror"
                               required minlength="8" autocomplete="new-password">
                        <div class="form-text">At least 8 characters.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted" for="password_confirmation">Confirm password</label>
                        <input type="password" name="password_confirmation" id="password_confirmation" class="form-control"
                               required minlength="8" autocomplete="new-password">
                    </div>
                @endif

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted" for="position">Position</label>
                    <input type="text" name="position" id="position" class="form-control"
                           value="{{ old('position', $invitation->position ?? $existingUser?->position) }}">
                </div>

                <div class="mb-4">
                    <label class="form-label small fw-semibold text-muted">Access</label>
                    <input type="text" class="form-control" value="{{ $invitableRoles[$invitation->role] ?? ucfirst(str_replace('_', ' ', $invitation->role)) }}" disabled>
                    <div class="form-text">Set by the person who invited you.</div>
                </div>

                <button class="btn btn-primary w-100">
                    <i class="bi bi-check2-circle"></i> Accept invitation
                </button>
            </form>

        @endif

    @endif

@endsection
