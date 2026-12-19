@extends('emails.layouts.base')

@section('title', 'Demande UGC à vérifier')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        {{ $title }}
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        <strong>{{ $producerName }}</strong> a envoyé une demande UGC sans preuve de prix. Elle attend votre vérification.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px; color: #374151; font-size: 15px; line-height: 1.6;">
        <tr>
            <td width="130" style="padding: 4px 0; color: #6b7280;">Type</td>
            <td style="padding: 4px 0;">{{ $kindLabel }}</td>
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
                <a href="{{ $reviewUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir la demande
                </a>
            </td>
        </tr>
    </table>

    <p style="margin: 0; color: #6b7280; font-size: 13px; line-height: 1.5;">
        Tant que vous n'avez pas décidé, la demande n'est ni payée ni visible d'une Face.
    </p>
@endsection
