@extends('emails.layouts.base')

@section('title', 'Une Face a renoncé à sa place')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        Bonjour{{ $producerName !== '' ? ' '.$producerName : '' }},
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        <strong>{{ $faceName !== '' ? $faceName : 'La Face' }}</strong> a renoncé à sa place pour «&nbsp;<strong>{{ $missionTitle }}</strong>&nbsp;».
    </p>

    @if($money !== null)
        <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">{{ $money }}</p>
    @endif

    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">{{ $opening }}</p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $actionUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    {{ $actionLabel }}
                </a>
            </td>
        </tr>
    </table>
@endsection
