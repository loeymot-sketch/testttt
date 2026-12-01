/**
 * [MUR COMPACT 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
 *
 * L'écran de statut tourné vers la salle (« En préparation » / « Prêt »). Mesuré à 1920×1080 avant :
 *   · la zone des numéros descendait à 1140 px sur un écran de 1080 : le bas de la liste était coupé ;
 *   · une seule colonne de numéros (~215 px sur 952) : une dizaine visibles, défilement automatique dès le 9ᵉ.
 * Après : rien de coupé, 3 colonnes sur une télé 1920 — 27 numéros affichés sans défilement (mesuré au navigateur),
 * et le défilement ne démarre que lorsque la zone est réellement pleine.
 */
import { describe, it, expect } from 'vitest';
import { readFileSync } from 'fs';
import { resolve } from 'path';
import {
    capaciteMur, CAPACITE_PAR_DEFAUT, LARGEUR_NUMERO, ECART_COLONNES, HAUTEUR_RANGEE,
} from '../../resources/js/support/murStatut';
import PreparingAndReadyComponent from '../../resources/js/components/admin/orderStatusScreen/PreparingAndReadyComponent.vue';

const lire = (chemin) => readFileSync(resolve(process.cwd(), chemin), 'utf-8');
const mur = lire('resources/js/components/admin/orderStatusScreen/PreparingAndReadyComponent.vue');
const ecran = lire('resources/js/components/admin/orderStatusScreen/OrderStatusScreenComponent.vue');
const stylesApp = lire('resources/css/app.css');

describe('capaciteMur — combien de numéros tiennent sans défiler', () => {
    it('télé 1920×1080 : panneau de 952 × 1020 px ⇒ 3 colonnes × 10 rangées', () => {
        expect(capaciteMur(952, 1020)).toBe(30);
    });

    it('écran 1366×768 : panneau de 675 × 708 px ⇒ 2 colonnes × 7 rangées', () => {
        expect(capaciteMur(675, 708)).toBe(14);
    });

    it('la dernière rangée n\'a pas besoin de sa marge basse : 14 numéros dans une zone de 660 px (1280×720)', () => {
        // Relecture adverse 2026-12-01 : les 14 numéros tenaient, mais la capacité calculée était 12 et la liste
        // défilait pour rien.
        expect(capaciteMur(675, 660)).toBe(14);
    });

    it('panneau étroit : une seule colonne, jamais zéro', () => {
        expect(capaciteMur(300, 708)).toBe(7);
        expect(capaciteMur(120, 60)).toBe(1);
    });

    it('zone non mesurable ⇒ ancien seuil fixe (jamais moins bien qu\'avant)', () => {
        expect(CAPACITE_PAR_DEFAUT).toBe(8);
        for (const [l, h] of [[0, 0], [0, 900], [900, 0], [NaN, 900], [undefined, undefined], [-5, 900]]) {
            expect(capaciteMur(l, h)).toBe(CAPACITE_PAR_DEFAUT);
        }
    });

    it('la règle de calcul et la grille CSS partagent les mêmes dimensions', () => {
        expect(mur).toContain(`grid-template-columns: repeat(auto-fit, minmax(${LARGEUR_NUMERO}px, 1fr));`);
        expect(mur).toContain(`column-gap: ${ECART_COLONNES}px;`);
        // 56 px × 1,1 d'interligne + 32 px de marge basse (`mb-8`).
        expect(HAUTEUR_RANGEE).toBe(94);
        expect(mur).toContain('[&_li]:mb-8 [&_li]:text-[56px] [&_li]:font-extrabold [&_li]:leading-[1.1]');
    });
});

describe('Écran de statut — rien de coupé, plusieurs colonnes, défilement seulement si plein', () => {
    it('chaque panneau est une colonne souple : la zone des numéros prend le reste (plus de `h-full` sous le titre)', () => {
        expect(mur.match(/overflow-hidden oss-colonne"/g).length).toBe(2);
        expect(mur.match(/thin-scrolling oss-zone"/g).length).toBe(2);
        expect(mur).not.toContain('thin-scrolling h-full');
        expect(mur).toMatch(/\.oss-colonne \{\s*display: flex;\s*flex-direction: column;/);
        expect(mur).toMatch(/\.oss-zone \{\s*flex: 1 1 0%;\s*min-height: 0;/);
    });

    it('le défilement automatique suit la capacité mesurée, plus le seuil fixe de 8', () => {
        expect(mur).toContain("preparingItems.length > capaciteColonne ? 'oss-autoscroll' : ''");
        expect(mur).toContain("preparedItems.length > capaciteColonne ? 'oss-autoscroll' : ''");
        expect(mur).not.toMatch(/Items\.length > 8/);
        expect(PreparingAndReadyComponent.data.call({}).capaciteColonne).toBe(8);
    });

    it('mesurerCapacite lit la zone réelle ; sans zone, il ne change rien', () => {
        const vm = { capaciteColonne: 8, $refs: { zoneNumeros: { clientWidth: 952, clientHeight: 1020 } } };
        PreparingAndReadyComponent.methods.mesurerCapacite.call(vm);
        expect(vm.capaciteColonne).toBe(30);
        const sansZone = { capaciteColonne: 8, $refs: {} };
        PreparingAndReadyComponent.methods.mesurerCapacite.call(sansZone);
        expect(sansZone.capaciteColonne).toBe(8);
    });

    it('la taille des numéros (56 px, lisible à 3 m) et les repères d\'état vide sont inchangés', () => {
        expect(mur.match(/\[&_li\]:text-\[56px\]/g).length).toBe(2);
        expect(mur).toContain('data-testid="oss-empty-preparing"');
        expect(mur).toContain('data-testid="oss-empty-ready"');
        expect(mur).toContain('data-testid="oss-stale-banner"');
    });

    it('la pastille « Connecté » de l\'équipe se réduit à un point sur le mur, et revient en cas de souci', () => {
        expect(ecran).toContain("document.documentElement.classList.add('mur-statut')");
        expect(ecran).toContain("document.documentElement.classList.remove('mur-statut')");
        // Seul l'état « ok » est réduit : reconnexion / pas de connexion gardent leur forme complète.
        expect(stylesApp).toMatch(/html\.mur-statut \[data-testid="connexion-pastille"\]\[data-etat="ok"\] \.cx-texte \{ display: none \}/);
        expect(stylesApp).not.toMatch(/html\.mur-statut \[data-testid="connexion-pastille"\](?!\[data-etat="ok"\])/);
    });
});
