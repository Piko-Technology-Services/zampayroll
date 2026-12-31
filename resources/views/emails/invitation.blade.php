@extends('emails.layouts.brand')

@php
    $roleName = \App\Models\CompanyRole::withoutGlobalScope('company')
        ->where('company_id', $invitation->company_id)
        ->where('key', $invitation->role)
        ->value('name') ?? ucfirst(str_replace('_', ' ', $invitation->role));
    $inviterName = $invitation->inviter->name ?? 'Your company administrator';
@endphp

@section('title', "You're invited to {$company->name}")
@section('preheader', "{$inviterName} has invited you to join {$company->name} on ZamPayroll.")
@section('eyebrow', 'Team invitation')
@section('heading', "Join {$company->name} on ZamPayroll")

@section('body')
    <p style="margin:0 0 14px;">Hello,</p>
    <p style="margin:0 0 14px;">
        <strong>{{ $inviterName }}</strong> has invited you to join <strong>{{ $company->name }}</strong>
        on ZamPayroll as <strong>{{ $roleName }}</strong>.
    </p>
    <p style="margin:0 0 4px;">Accept the invitation to set up your access. It only takes a minute.</p>

    @include('emails.partials.button', ['url' => $acceptUrl, 'label' => 'Accept invitation'])

    @if($company->access_code)
        <p style="margin:0 0 14px;padding:12px 16px;background:#F1F4F2;border-radius:10px;">
            Company access code:
            <strong style="font-family:Consolas,Menlo,monospace;font-size:16px;letter-spacing:.06em;color:#00742D;">{{ $company->access_code }}</strong>
        </p>
    @endif

    <p style="margin:0 0 14px;font-size:13px;color:#6B6F78;">
        This invitation expires on {{ $invitation->expires_at->format('j F Y, H:i') }}.
        If you weren't expecting it, you can safely ignore this email.
    </p>
@endsection

@section('footer_note')
    <div style="word-break:break-all;">Button not working? Copy this link into your browser:<br>{{ $acceptUrl }}</div>
@endsection
