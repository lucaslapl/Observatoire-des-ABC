<?php

namespace App\Exceptions;

/**
 * Refus métier de publication d'une contribution.
 *
 * Lancée pour faire échouer la transaction englobante « création +
 * application » des contrôleurs (M19) : la contribution et ses écritures
 * partielles sont annulées ensemble, puis le contrôleur attrape cette
 * exception pour rendre la réponse contrôlée (422 JSON ou redirection
 * avec message) au lieu d'une 500 ou d'une ligne orpheline.
 */
class PublicationContributionRefusee extends \RuntimeException {}
