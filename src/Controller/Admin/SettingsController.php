<?php
/**
 * Quince
 *
 * @author    Quince Project <quinceproject@proton.me>
 * @copyright Since 2026 Marcin Gajewski
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Quince\FeatureRank\Controller\Admin;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;
use Module;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use Quince\Engine\Controller\Admin\QuinceController;
use Quince\FeatureRank\Facets\FacetTemplate;
use Quince\FeatureRank\Rank\Calculator;
use Quince\FeatureRank\Rank\Overrides;
use Quince\FeatureRank\Rank\Podglad;
use Quince\FeatureRank\Rank\Storage;
use Quince\FeatureRank\Settings\RankSettings;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ekran rankingu cech.
 *
 * Ranking jest wyliczany, nie ustawiany, więc ten ekran przede wszystkim POKAZUJE,
 * dlaczego w danej kategorii wygrały akurat te cechy.
 *
 * Widok jest PO JEDNEJ KATEGORII, a nie zrzutem wszystkich naraz.
 */
class SettingsController extends QuinceController
{
    private const DOMENA = 'Modules.Quincefeaturerank.Admin';

    public function __construct(
        private readonly Storage $storage,
        private readonly RankSettings $ustawienia = new RankSettings()
    ) {
    }

    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))", message: 'You do not have permission to view this.')]
    public function indexAction(Request $request): Response
    {
        $idShop = (int) $this->getContext()->shop->id;
        $idLang = (int) $this->getContext()->language->id;

        $kategorie = $this->kategorie($idLang, $idShop);
        $wybrana = $this->wybrana($request, $kategorie);
        $podsumowanie = $this->podsumowanie($kategorie, $idShop);

        return $this->renderPanel(
            '@Modules/quince_feature_rank/views/templates/admin/settings.html.twig',
            [
                'kategorie' => $kategorie,
                'wybrana' => $wybrana,
                'podglad' => $wybrana === null
                    ? ['produktow' => 0, 'cechy' => []]
                    : (new Podglad())->dlaKategorii($wybrana['id'], $idShop, $idLang),
                'podsumowanie' => $podsumowanie,
                'filtry' => $this->filtry($idShop, $idLang, $podsumowanie['kiedy']),
                'progi' => $this->ustawienia->all(),
                'pokrycie' => $this->ustawienia->procent(),
                'layoutTitle' => $this->trans('Feature ranking', self::DOMENA),
                'layoutTitleDomain' => self::DOMENA,
                'quinceRoute' => 'quince_feature_rank_settings',
            ]
        );
    }

    /**
     * Zapisuje i przelicza dokładnie tyle, ile zmiana obejmuje.
     *
     * Decyzja przy cesze dotyczy jednej kategorii, więc przelicza się jedna
     * kategoria. Warunki z górnej karty obowiązują w całym sklepie, więc ich
     * zmiana pociąga przeliczenie wszystkiego. Bez tego rozróżnienia zapis
     * jednego przypięcia uruchamiał przeliczenie kilku tysięcy kategorii.
     *
     * Przeliczenie idzie od razu, a nie na żądanie: bez niego zapisane wyniki
     * zostałyby te sprzed zmiany, więc ekran pokazywałby jedno, a karty
     * produktów drugie, i nic by nie mówiło, że trzeba jeszcze coś kliknąć.
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function saveAction(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('quince_feature_rank_save', $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->trans('Invalid security token, please try again.', self::DOMENA));

            return $this->redirectToRoute('quince_feature_rank_settings', [
                'id_category' => (int) $request->request->get('id_category'),
            ]);
        }

        $idShop = (int) $this->getContext()->shop->id;
        $idCategory = (int) $request->request->get('id_category');

        $przedZmiana = $this->ustawienia->warunki();
        $this->ustawienia->save($request->request->all());
        $warunkiZmienione = $this->ustawienia->warunki() !== $przedZmiana;

        $this->zapiszDecyzje($request, $idShop);
        $wszedzieZmienione = $this->zapiszWszedzie($request, $idShop);

        $modul = Module::getInstanceByName('quince_feature_rank');

        // Pominięcie we wszystkich kategoriach zmienia ranking każdej z nich.
        if ($warunkiZmienione || $wszedzieZmienione) {
            $ile = $modul->przeliczSklep($idShop);

            $this->addFlash('success', $this->trans(
                'Saved. Conditions changed, so the ranking was recomputed for %count% categories.',
                self::DOMENA,
                ['%count%' => $ile]
            ));
            $this->filtryPoPrzeliczeniu($idShop);
        } else {
            if ($idCategory > 0) {
                $modul->przeliczKategorie($idCategory, $idShop);
            }

            $this->addFlash('success', $this->trans(
                'Saved. Ranking recomputed for this category.',
                self::DOMENA
            ));
        }

        // Powrót na oglądaną kategorię, a nie na domyślną: decyzje w tabeli są
        // jej decyzjami, więc ekran po zapisie musi pokazać ich skutek.
        return $this->redirectToRoute('quince_feature_rank_settings', [
            'id_category' => $idCategory,
        ]);
    }

    /**
     * Decyzje o cechach w oglądanej kategorii: przypięcie, pominięcie albo brak.
     *
     * Przychodzą wszystkie naraz, razem z warunkami: jedno kliknięcie zapisu
     * po dowolnej liczbie zmian w tabeli.
     */
    private function zapiszDecyzje(Request $request, int $idShop): void
    {
        $idCategory = (int) $request->request->get('id_category');
        $przyslane = $request->request->all('override');

        if ($idCategory <= 0 || !is_array($przyslane)) {
            return;
        }

        $overrides = new Overrides();

        foreach ($przyslane as $idFeature => $stan) {
            $overrides->ustaw($idCategory, $idShop, (int) $idFeature, (string) $stan);
        }
    }

    /**
     * Pominięcie we wszystkich kategoriach dla cech z oglądanej tabeli.
     *
     * Zapisujemy tylko cechy, które przyszły z formularza: cecha pominięta
     * wszędzie, a nieobecna w tej kategorii, zostaje pominięta.
     *
     * @return bool czy coś się zmieniło (wtedy trzeba przeliczyć cały sklep)
     */
    private function zapiszWszedzie(Request $request, int $idShop): bool
    {
        $przyslane = $request->request->all('everywhere');

        if (!is_array($przyslane) || $przyslane === []) {
            return false;
        }

        $overrides = new Overrides();
        $teraz = array_flip($overrides->pominieteWszedzie($idShop));
        $zmiana = false;

        foreach ($przyslane as $idFeature => $wartosc) {
            $pomin = (string) $wartosc === '1';

            if ($pomin === isset($teraz[(int) $idFeature])) {
                continue;
            }

            $overrides->ustawWszedzie($idShop, (int) $idFeature, $pomin);
            $zmiana = true;
        }

        return $zmiana;
    }

    /**
     * Przelicza ranking dla bieżącego sklepu.
     *
     * Ręcznie, z panelu, żeby skutek zmian w cechach było widać od razu,
     * bez czekania na przeliczenie w tle.
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function recomputeAction(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('quince_feature_rank_recompute', $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->trans('Invalid security token, please try again.', self::DOMENA));

            return $this->redirectToRoute('quince_feature_rank_settings');
        }

        $idShop = (int) $this->getContext()->shop->id;
        $modul = Module::getInstanceByName('quince_feature_rank');
        $ile = $modul->przeliczSklep($idShop);

        $this->addFlash('success', $this->trans(
            'Ranking recomputed for %count% categories.',
            self::DOMENA,
            ['%count%' => $ile]
        ));
        $this->filtryPoPrzeliczeniu($idShop);

        return $this->redirectToRoute('quince_feature_rank_settings');
    }

    /**
     * Cechy z rankingu do wskazanego szablonu filtrów, bez przeliczania
     * rankingu: np. po zmianie pominięć albo po leniwym przeliczeniu kategorii,
     * które samo filtrów nie rusza.
     */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function facetsUpdateAction(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('quince_feature_rank_facets_update', $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->trans('Invalid security token, please try again.', self::DOMENA));

            return $this->redirectToRoute('quince_feature_rank_settings');
        }

        $filtry = new FacetTemplate();
        $idSzablonu = $this->ustawienia->szablonFiltrow();

        if (!$filtry->dostepny() || !$filtry->istnieje($idSzablonu)) {
            $this->addFlash('error', $this->trans('Choose the filter template first and save.', self::DOMENA));

            return $this->redirectToRoute('quince_feature_rank_settings');
        }

        $this->zapiszFiltry($filtry, $idSzablonu, (int) $this->getContext()->shop->id);

        return $this->redirectToRoute('quince_feature_rank_settings');
    }

    /** Szablon filtrów sprzed ostatniego zapisu modułu, znak w znak. */
    #[AdminSecurity("is_granted('update', request.get('_legacy_controller'))", message: 'You do not have permission to change this.')]
    public function facetsRestoreAction(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('quince_feature_rank_facets_restore', $request->request->get('_csrf_token'))) {
            $this->addFlash('error', $this->trans('Invalid security token, please try again.', self::DOMENA));

            return $this->redirectToRoute('quince_feature_rank_settings');
        }

        $filtry = new FacetTemplate();

        if ($filtry->dostepny() && $filtry->przywroc($this->ustawienia->szablonFiltrow())) {
            $this->addFlash('success', $this->trans('The previous filter template is back.', self::DOMENA));
        } else {
            $this->addFlash('error', $this->trans('There is no previous version of the filter template to restore.', self::DOMENA));
        }

        return $this->redirectToRoute('quince_feature_rank_settings');
    }

    /**
     * Po przeliczeniu wszystkich kategorii: filtry z nowego rankingu, jeśli
     * sklep tak ustawił i wskazał istniejący szablon. Przeliczenie jednej
     * kategorii filtrów nie rusza, bo przebudowa przypisań obejmuje cały sklep.
     */
    private function filtryPoPrzeliczeniu(int $idShop): void
    {
        $filtry = new FacetTemplate();
        $idSzablonu = $this->ustawienia->szablonFiltrow();

        if ($this->ustawienia->filtryWlaczone() && $filtry->dostepny() && $filtry->istnieje($idSzablonu)) {
            $this->zapiszFiltry($filtry, $idSzablonu, $idShop);
        }
    }

    private function zapiszFiltry(FacetTemplate $filtry, int $idSzablonu, int $idShop): void
    {
        $ile = $filtry->zapisz($idSzablonu, $idShop, (int) $this->getContext()->language->id);
        $this->ustawienia->zapamietajFiltry();

        $this->addFlash('success', $this->trans(
            'Filters updated: %count% features in the filter template.',
            self::DOMENA,
            ['%count%' => $ile]
        ));
    }

    /**
     * Dane sekcji „Filtry na listingu”.
     *
     * @return array<string,mixed>
     */
    private function filtry(int $idShop, int $idLang, ?string $rankingKiedy): array
    {
        $filtry = new FacetTemplate();

        if (!$filtry->dostepny()) {
            return ['dostepny' => false];
        }

        $idSzablonu = $this->ustawienia->szablonFiltrow();
        $kiedy = $this->ustawienia->filtryKiedy();

        return [
            'dostepny' => true,
            'wlaczone' => $this->ustawienia->filtryWlaczone(),
            'szablony' => $filtry->szablony(),
            'szablon' => $filtry->istnieje($idSzablonu) ? $idSzablonu : 0,
            'cechy' => $filtry->cechy($idShop, $idLang),
            'wszystkich' => $filtry->wszystkichCech($idShop),
            'kiedy' => $kiedy,
            // Ranking nowszy od filtrów: przeliczona kategoria (także leniwie,
            // przy wizycie klienta) zmieniła listę cech, a szablon jest sprzed tego.
            'nieaktualne' => $kiedy !== null && $rankingKiedy !== null && $rankingKiedy > $kiedy,
            'kopia' => $filtry->istnieje($idSzablonu) ? $filtry->kopiaZDnia($idSzablonu) : null,
        ];
    }

    /**
     * Kategoria pokazywana na ekranie: z adresu albo pierwsza, która coś ma.
     *
     * Pierwsza Z RANKINGIEM, a nie pierwsza z brzegu: ekran otwarty na kategorii
     * bez wyniku wygląda jak zepsuty, choć pusty wynik jest tam poprawny.
     *
     * @param array<int,array<string,mixed>> $kategorie
     *
     * @return array<string,mixed>|null
     */
    private function wybrana(Request $request, array $kategorie): ?array
    {
        $zAdresu = (int) $request->query->get('id_category');

        foreach ($kategorie as $kategoria) {
            if ($kategoria['id'] === $zAdresu) {
                return $kategoria;
            }
        }

        foreach ($kategorie as $kategoria) {
            if ($kategoria['ma_ranking']) {
                return $kategoria;
            }
        }

        return $kategorie[0] ?? null;
    }

    /**
     * Drzewo kategorii z informacją, czy każda ma własny ranking.
     *
     * @return array<int,array{id:int,name:string,depth:int,parent:int,sciezka:int[],dzieci:bool,ma_ranking:bool}>
     */
    private function kategorie(int $idLang, int $idShop): array
    {
        // Złączenie po języku ORAZ po sklepie: `category_lang` ma wiersz na każdą
        // parę język–sklep, więc samo `id_lang` daje tyle kopii każdej kategorii,
        // ile sklep ma sklepów.
        $wiersze = Db::getInstance()->executeS(
            'SELECT c.id_category, c.id_parent, c.level_depth, cl.name,
                    (SELECT COUNT(*) FROM ' . _DB_PREFIX_ . Storage::TABELA . ' r
                      WHERE r.id_category = c.id_category AND r.id_shop = ' . $idShop . ') AS cech
             FROM ' . _DB_PREFIX_ . 'category c
             INNER JOIN ' . _DB_PREFIX_ . 'category_lang cl
                 ON cl.id_category = c.id_category
                 AND cl.id_lang = ' . $idLang . '
                 AND cl.id_shop = ' . $idShop . '
             INNER JOIN ' . _DB_PREFIX_ . 'category_shop cs
                 ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop . '
             WHERE c.active = 1 AND c.level_depth > 1
             ORDER BY c.nleft'
        );

        $kategorie = [];
        $rodzice = [];

        foreach (is_array($wiersze) ? $wiersze : [] as $w) {
            $id = (int) $w['id_category'];
            $parent = (int) $w['id_parent'];
            $rodzice[$id] = $parent;

            $kategorie[$id] = [
                'id' => $id,
                'name' => (string) $w['name'],
                'parent' => $parent,
                // Poziom liczony od kategorii głównej, żeby wcięcie zaczynało się od zera.
                'depth' => max(0, (int) $w['level_depth'] - 2),
                'ma_ranking' => (int) $w['cech'] > 0,
            ];
        }

        // Ścieżka przodków i informacja o dzieciach: drzewo w panelu musi wiedzieć,
        // co zwinąć i przy czym postawić strzałkę. Liczymy to raz tutaj, bo w szablonie
        // wychodziłaby z tego pętla po pętli przy każdym wierszu.
        foreach ($kategorie as $id => $kategoria) {
            $sciezka = [];
            $biezacy = $kategoria['parent'];

            while (isset($rodzice[$biezacy])) {
                $sciezka[] = $biezacy;
                $biezacy = $rodzice[$biezacy];
            }

            $kategorie[$id]['sciezka'] = $sciezka;
            $kategorie[$id]['dzieci'] = in_array($id, $rodzice, true);
        }

        return array_values($kategorie);
    }

    /**
     * Stan całości nad drzewem: ile kategorii ma własny ranking, ile bierze z góry.
     *
     * @param array<int,array<string,mixed>> $kategorie
     *
     * @return array<string,mixed>
     */
    private function podsumowanie(array $kategorie, int $idShop): array
    {
        $zRankingiem = count(array_filter($kategorie, static fn (array $k): bool => $k['ma_ranking']));

        return [
            'wszystkich' => count($kategorie),
            'z_rankingiem' => $zRankingiem,
            'dziedziczy' => count($kategorie) - $zRankingiem,
            'kiedy' => $this->kiedyLiczone($idShop),
        ];
    }

    private function kiedyLiczone(int $idShop): ?string
    {
        $wartosc = Db::getInstance()->getValue(
            'SELECT MAX(computed_at) FROM ' . _DB_PREFIX_ . Storage::TABELA . ' WHERE id_shop = ' . $idShop
        );

        return $wartosc === false || $wartosc === null || $wartosc === '' ? null : (string) $wartosc;
    }
}
