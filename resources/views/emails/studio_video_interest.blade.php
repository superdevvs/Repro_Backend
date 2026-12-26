@extends('emails.layouts.master')
@section('title', 'Your first-month Studio offer')
@section('preheader', 'Compare the extra usage included in your first month on a new monthly or annual plan.')
@section('hero')
<p class="dark-muted" style="margin:0 0 12px;color:#0088ff;font-size:12px;font-weight:700;letter-spacing:1.2px;">STUDIO VIDEO LAUNCH</p>
<h1>More room for your first month of video.</h1>
@endsection
@section('content')
<p>You asked us to send the launch offer. Choose a new Studio subscription and get extra usage for your first month.</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;border:1px solid #0088ff;border-radius:16px;">
    <tr><td style="padding:22px 24px;">
        <p class="dark-muted" style="margin:0 0 8px;font-size:12px;font-weight:700;letter-spacing:1px;">ANY ANNUAL PLAN</p>
        <p style="margin:0 0 4px;font-size:38px;line-height:46px;letter-spacing:-1px;font-weight:700;">+{{ $annual }}%</p>
        <p style="margin:0;font-size:15px;line-height:22px;">Double your usual monthly usage for month one.</p>
    </td></tr>
</table>
<h2>Prefer to pay monthly?</h2>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px;">
    @foreach($monthly as $plan => $bonus)
        <tr>
            <td style="padding:12px 0;border-bottom:1px solid #dce1e6;">{{ $plan }} monthly</td>
            <td align="right" style="padding:12px 0;border-bottom:1px solid #dce1e6;font-weight:700;">+{{ $bonus }}% usage</td>
        </tr>
    @endforeach
</table>
<p>One bonus applies. The annual bonus replaces the monthly bonus. Standard usage resumes in month two.</p>
<p><a href="{{ $plansUrl }}" class="button">Compare Studio plans</a></p>
<p class="dark-muted" style="font-size:12px;line-height:19px;">You requested this one-time email in Studio. Your subscription and account balance haven't changed.</p>
@endsection
