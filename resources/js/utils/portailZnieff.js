/* Liens vers znieff.fr, projet indépendant des institutions publiques qui
   donne une fiche dédiée à chaque ZNIEFF, site Natura 2000, aire protégée
   et commune. Les identifiants (id national INPN 9 chiffres, sitecode
   européen FR…, id MNHN des aires) sont repris tels quels dans les URL ;
   les communes sont indexées par le slug de leur nom. */

export const PORTAIL_ZNIEFF_URL = 'https://znieff.fr';

/** URL de la fiche d'une ZNIEFF sur znieff.fr, ou null. */
export function lienZnieffPortail(idNational) {
    if (idNational === null || idNational === undefined || idNational === '') return null;
    return `${PORTAIL_ZNIEFF_URL}/znieff/${idNational}`;
}

/** URL de la fiche d'un site Natura 2000 sur znieff.fr, ou null. */
export function lienNaturaPortail(sitecode) {
    if (sitecode === null || sitecode === undefined || sitecode === '') return null;
    return `${PORTAIL_ZNIEFF_URL}/natura/${sitecode}`;
}

/** URL de la fiche d'une aire protégée sur znieff.fr, ou null. */
export function lienAirePortail(idMnhn) {
    if (idMnhn === null || idMnhn === undefined || idMnhn === '') return null;
    return `${PORTAIL_ZNIEFF_URL}/ap/${idMnhn}`;
}

/** Slug d'une commune, équivalent JS de Str::slug côté portail :
    « L'Abergement-Clémenciat » → « l-abergement-clemenciat ». */
export function slugCommune(nom) {
    const base = String(nom ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
    return base === '' ? 'commune' : base;
}

/** URL de la fiche commune sur znieff.fr, ou null. Attention : en cas de
    noms de communes identiques, le portail suffixé le slug du code INSEE
    pour la seconde ; le lien calculé ici peut alors ne pas aboutir. */
export function lienCommunePortail(nomCommune) {
    if (nomCommune === null || nomCommune === undefined || nomCommune === '') return null;
    return `${PORTAIL_ZNIEFF_URL}/commune/${slugCommune(nomCommune)}`;
}
