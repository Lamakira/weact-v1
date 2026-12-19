@extends('emails.layouts.base')

@section('title', 'Booking UGC clos')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        {{ $dealName }}
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        Ce booking UGC est clos parce que la Face est partie. L'argent a été rendu au Producteur en crédit.
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px; color: #374151; font-size: 15px; line-height: 1.6;">
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Raison</td>
            <td style="padding: 4px 0;">{{ $reasonLabel }}</td>
        </tr>
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Producteur</td>
            <td style="padding: 4px 0;">{{ $producerName }}</td>
        </tr>
        <tr>
            <td width="110" style="padding: 4px 0; color: #6b7280;">Montant rendu</td>
            <td style="padding: 4px 0;">{{ $amount }}</td>
        </tr>
    </table>

    {{-- CTA button --}}
    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $bookingUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir le booking
                </a>
            </td>
        </tr>
    </table>
@endsection
