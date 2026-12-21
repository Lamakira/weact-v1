@extends('emails.layouts.base')

@section('title', 'Litige UGC à trancher')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        {{ $typeLabel }}
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        <strong>{{ $openedByName }}</strong> a ouvert un litige. Il attend votre décision.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px; color: #374151; font-size: 15px; line-height: 1.6;">
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Face</td>
            <td style="padding: 4px 0;">{{ $faceName }}</td>
        </tr>
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Producteur</td>
            <td style="padding: 4px 0;">{{ $producerName }}</td>
        </tr>
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Type</td>
            <td style="padding: 4px 0;">{{ $formula }}</td>
        </tr>
    </table>

    {{-- CTA button --}}
    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $disputeUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir le litige
                </a>
            </td>
        </tr>
    </table>

    <p style="margin: 0; color: #6b7280; font-size: 13px; line-height: 1.5;">
        Le message du signalement se lit uniquement dans le back-office.
    </p>
@endsection
