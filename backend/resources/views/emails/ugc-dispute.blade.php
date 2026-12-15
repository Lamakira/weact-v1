@extends('emails.layouts.base')

@section('title', $heading)

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        Bonjour{{ $recipientName !== '' ? ' '.$recipientName : '' }},
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">{{ $text }}</p>

    @if($reason !== '')
        <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f9fafb; border-radius: 6px; margin: 0 0 24px;">
            <tr>
                <td style="padding: 16px 20px;">
                    <p style="margin: 0 0 6px; color: #6b7280; font-size: 13px;">{{ $reasonTitle }}</p>
                    <p style="margin: 0; color: #111827; font-size: 14px; line-height: 1.5; white-space: pre-line;">{{ $reason }}</p>
                </td>
            </tr>
        </table>
    @endif

    {{-- CTA button --}}
    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $disputeUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #167686; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir le litige
                </a>
            </td>
        </tr>
    </table>
@endsection
