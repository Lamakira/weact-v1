<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Mail\UgcPrestationVisitConfirmedMail;
use Tests\TestCase;

/**
 * E-mail Producteur « Passage confirmé » (#320) : tournure neutre, guillemets français avec espaces
 * insécables, pas de « passage . » sans nom de prestation, bouton « Voir les photos » seulement
 * avec des photos.
 */
final class UgcPrestationVisitConfirmedMailTest extends TestCase
{
    public function test_the_visit_sentence_is_neutral_and_quotes_the_prestation(): void
    {
        $text = $this->text($this->mail('Aïcha Bello', 'Soin visage éclat 60 min', 2));

        $this->assertStringContainsString(
            "Aïcha Bello a confirmé son passage pour «\u{00A0}Soin visage éclat 60 min\u{00A0}». "
            ."Aïcha Bello a maintenant 3\u{00A0}jours pour livrer la vidéo sur place.",
            $text,
        );
        $this->assertStringNotContainsString('Elle ', $text);
        $this->assertStringContainsString('Voir les photos', $text);
    }

    public function test_without_a_name_the_sentence_ends_right_after_the_visit(): void
    {
        $text = $this->text($this->mail('', '', 1));

        $this->assertStringContainsString(
            "La Face a confirmé son passage. La Face a maintenant 3\u{00A0}jours pour livrer la vidéo sur place.",
            $text,
        );
        $this->assertStringNotContainsString('passage .', $text);
    }

    public function test_the_photos_button_needs_photos(): void
    {
        $text = $this->text($this->mail('Aïcha Bello', 'Soin visage éclat 60 min', 0));

        $this->assertStringNotContainsString('Voir les photos', $text);
        $this->assertStringNotContainsString('photo de son passage', $text);
    }

    private function mail(string $faceName, string $prestationName, int $photos): UgcPrestationVisitConfirmedMail
    {
        return new UgcPrestationVisitConfirmedMail(
            producerName: 'Nala Spa',
            faceName: $faceName,
            prestationName: $prestationName,
            dealUrl: 'https://weact.test/producer/bookings/b-1',
            photosCount: $photos,
            onSiteDays: 3,
        );
    }

    /** Texte lu : balises retirées, entités décodées, blancs ordinaires ramenés à un seul. */
    private function text(UgcPrestationVisitConfirmedMail $mail): string
    {
        $text = html_entity_decode(strip_tags($mail->render()), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[ \t\r\n]+/', ' ', $text));
    }
}
