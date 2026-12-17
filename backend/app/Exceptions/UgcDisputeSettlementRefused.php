<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * La clôture d'un deal par un litige ne ferait pas ce qui est annoncé à l'admin. Levée dans la
 * transaction de la décision pour l'annuler en entier ; UgcDisputeService::resolve la rend en `blocked`.
 * Une erreur de base n'en est pas une : elle remonte, et la décision peut être relancée.
 */
class UgcDisputeSettlementRefused extends \LogicException
{
    /** Lu par l'admin. Le détail technique est dans l'exception, journalisée. */
    public const MESSAGE = "Cette décision n'a pas pu être appliquée à ce deal\u{00A0}: rien n'a été enregistré et aucun argent n'a bougé. Faites vérifier le deal par l'équipe technique avant de trancher.";
}
