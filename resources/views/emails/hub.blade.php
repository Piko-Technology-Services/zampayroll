@extends('emails.layouts.brand')

@section('title', $msg->subject)
@section('preheader', $msg->lines[0] ?? $msg->heading)
@section('eyebrow', match ($msg->kind) {
    'material' => 'New partner training',
    'event' => 'New partner event',
    'registered' => 'Registration confirmed',
    'reminder' => 'Event reminder',
    'cancelled' => 'Event cancelled',
    default => 'ZamPayroll partners',
})
@section('heading', $msg->heading)

@section('body')
    @foreach(array_filter($msg->lines) as $line)
        <p style="margin:0 0 14px;">{{ $line }}</p>
    @endforeach

    @if($msg->details)
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F6F2;border-radius:12px;margin:0 0 14px;font-size:14px;">
            @foreach($msg->details as $label => $value)
                <tr>
                    <td style="padding:8px 14px;color:#45524A;width:90px;vertical-align:top;">{{ $label }}</td>
                    <td style="padding:8px 14px;color:#14161A;font-weight:600;word-break:break-all;">
                        @if(str_starts_with((string) $value, 'http'))<a href="{{ $value }}" style="color:#00742D;">{{ $value }}</a>@else{{ $value }}@endif
                    </td>
                </tr>
            @endforeach
        </table>
    @endif

    @if($msg->buttonUrl)
        @include('emails.partials.button', ['url' => $msg->buttonUrl, 'label' => $msg->buttonLabel ?? 'Open'])
    @endif
@endsection

@section('footer_note')
    @if($to->unsubscribeUrl)
        <div>You're getting this because you follow ZamPayroll partner training. <a href="{{ $to->unsubscribeUrl }}" style="color:#8A8D96;">Unsubscribe</a></div>
    @endif
@endsection
