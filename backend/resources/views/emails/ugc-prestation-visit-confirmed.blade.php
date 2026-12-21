@extends('emails.layouts.base')

@section('title', 'Passage confirmé par la Face')

@section('content')
    <h2 style="margin: 0 0 16px; color: #111827; font-size: 20px; font-weight: 700; line-height: 1.3;">
        Bonjour{{ $producerName !== '' ? ' '.$producerName : '' }},
    </h2>
    <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
        <strong>{{ $faceName !== '' ? $faceName : 'La Face' }}</strong> a confirmé son passage{!! $prestationName !== '' ? ' pour «&nbsp;<strong>'.e($prestationName).'</strong>&nbsp;»' : '' !!}.
        {{ $faceName !== '' ? $faceName : 'La Face' }} a maintenant {{ $onSiteDays }}&nbsp;jours pour livrer la vidéo sur place.
    </p>

    @if($photosCount > 0)
        <p style="margin: 0 0 20px; color: #374151; font-size: 15px; line-height: 1.6;">
            {{ $photosCount }} photo{{ $photosCount > 1 ? 's' : '' }} de son passage
            {{ $photosCount > 1 ? 'sont jointes' : 'est jointe' }} au deal&nbsp;: vous {{ $photosCount > 1 ? 'les' : 'la' }} trouverez dans son suivi.
        </p>
    @endif

    @if($photosCount > 0)
    <table width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 24px;">
        <tr>
            <td align="center">
                <a href="{{ $dealUrl }}" style="display: inline-block; padding: 14px 32px; background-color: #198496; color: #ffffff; text-decoration: none; border-radius: 6px; font-size: 15px; font-weight: 600;">
                    Voir les photos
                </a>
            </td>
        </tr>
    </table>
    @endif
@endsection
