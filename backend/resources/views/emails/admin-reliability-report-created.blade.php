@extends('emails.layouts.base')

@section('title', 'Signalement de fiabilité à classer')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        {{ $productName }}
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        <strong>{{ $faceName }}</strong> a répondu que la valeur annoncée ne correspond pas. Le signalement attend votre classement.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px; color: #374151; font-size: 15px; line-height: 1.6;">
        <tr>
            <td width="130" style="padding: 4px 0; color: #6b7280;">Producteur</td>
            <td style="padding: 4px 0;">{{ $producerName }}</td>
        </tr>
        <tr>
            <td width="130" style="padding: 4px 0; color: #6b7280;">Valeur déclarée</td>
            <td style="padding: 4px 0;">{{ $declaredValue }}</td>
        </tr>
    </table>

    {{-- CTA button --}}
    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $reportUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir le signalement
                </a>
            </td>
        </tr>
    </table>

    <p style="margin: 0; color: #6b7280; font-size: 13px; line-height: 1.5;">
        Le Producteur ne sait pas qu'un signalement existe.
    </p>
@endsection
