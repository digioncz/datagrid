<?php
namespace Digioncz\Datagrid;
use Nette\Application\UI\Control;
use Nette\Database\SqlLiteral;

class ListFactory extends Control
{

    private bool $debug = false;

    // nazev Nette session sekce - sdileny pro perzistenci poctu na stranku i pro CSRF token
    private const SESSION_SECTION = 'Digioncz.Datagrid';

    public array $list = [];
    public array $per_page_options = [10, 100, 1000, 'all'];
    public int|string $per_page = 10;

    public array $quickFilters = [];

    /** @var callable|null */
    public $rowClass = null;
    public array $filter = []; // pokud jsou nejake filtry aktivni

    public bool $toolbarSearch = false;
    public bool $toolbarSearchAdvanced = false;
    public bool $includeJqueryUi = false;
    public string|false $groupBy = false;
    public bool $csvExport = false;

    // pokud je nastaveno (setSqlItemCount), pouzije se misto automatickeho COUNT dotazu
    public ?int $sql_item_count = null;
    public string $customHtml = '';

    // data nasbirana pro CSV export (plni se v sablone misto driveho zapisu do $_POST)
    private array $exportData = [];

    public bool $hidableColumns = false;

    public bool $defaultHideSearch = false;

    public bool $compactMode = false;

    /** @var \Nette\Database\Explorer|mixed */
    public $database;

    private array $internalParameters = [];
    private array $apiParams = [];

    private string $dataSourceType = 'nette_database';

    private bool $prepared = false;

    // nejvyssi pocet radku pro volbu "vse" a export vseho (null = bez omezeni)
    private ?int $maxRows = null;

    // whitelist sloupcu, podle kterych lze radit i kdyz nejsou pridany pres addColumn (musi vsak byt v SQL)
    private array $allowedExtraSortColumns = [];

    // povolene operatory filtru - whitelist proti injection pres $_GET['stype']
    private static array $allowedFilterOperators = [
        'same', 'not_same',
        'like', 'not_like',
        'is_empty', 'is_not_empty',
        'smaller', 'smaller_equal',
        'bigger', 'bigger_equal',
        'special_date',
    ];

    public function __construct($database) {

        $this->database = $database;

        $this->list["columns"] = [];
        $this->list["buttons"] = [];
        $this->list["group_actions"] = [];

    }

    // zachovani stavu komponenty pri generovani URL - ruzne listy na strance si nepropadaji stavem
    // explicitni link args (napr. n:href="this, 'page' => 2") prepise hodnoty z tohoto pole
    public function saveState(array &$params): void
    {
        parent::saveState($params);

        $stateKeys = ['sort', 'sort_w', 'page', 's', 'stype', 'quickfilter'];
        foreach ($stateKeys as $key) {
            $value = $this->getParameter($key);
            if ($value !== null && $value !== '' && $value !== []) {
                $params[$key] = $value;
            }
        }
    }

    public function handleExport($data): void {

        // Odkaz v sablone je pouze UI; signal lze zavolat primo, proto export overit i na serveru.
        if(!$this->csvExport) {
            $this->getPresenter()->error('CSV export is not enabled.', 403);
        }

        // parametr data se vyuziva na porovnani
        if($data == 'all') {
            $this->list['export_all'] = $data;
        }

        $this->prepare();

        $this->template->export = true;

        // render naplni $this->exportData (viz list.latte, addExportCell); vystup templatu zahazujeme
        $this->exportData = [];
        ob_start();
        $this->template->render(__DIR__ . '/export.latte');
        ob_end_clean();


        $head = [];
        foreach($this->list["columns"] as $col) {
            $head[] = $col->name;
        }

        $exportData = $this->exportData;

        $this->getPresenter()->sendResponse(new \Nette\Application\Responses\CallbackResponse(
            function ($httpRequest, $httpResponse) use ($head, $exportData) {

                $nazev = 'export_'.date('Y-m-d_Hi').'.csv';

                // export obsahuje data z administrace - nesmi zustat v cache prohlizece ani sdilene proxy
                $httpResponse->setHeader('Expires', '0');
                $httpResponse->setHeader('Cache-Control', 'private, no-store');
                $httpResponse->setHeader('Content-Description', 'File Transfer');
                $httpResponse->setHeader('Content-Type', 'text/csv; charset=UTF-8');
                $httpResponse->setHeader('Content-Disposition', 'attachment; filename="'.$nazev.'"');
                $httpResponse->setHeader('Content-Transfer-Encoding', 'binary');

                $fp = fopen('php://output', 'w');

                // BOM kvuli korektnimu UTF-8 v Excelu
                fwrite($fp, chr(0xEF).chr(0xBB).chr(0xBF));

                // prazdny escape znak - s vychozim '\' zustane uvozovka za zpetnym lomitkem nezdvojena,
                // Excel na ni bunku ukonci a zbytek hodnoty nacte jako dalsi bunky (obejiti ochrany proti vzorcum nize)
                fputcsv($fp, $head, ';', '"', '');

                foreach($exportData as $val) {
                    $radek = [];
                    foreach($val as $v) {
                        $bunka = trim(strip_tags((string)$v));
                        // ochrana proti formula/CSV injection - bunky zacinajici =,+,-,@ (a nejsou cislo) predznacit apostrofem,
                        // aby je Excel/Sheets nebraly jako vzorec; cisla (vc. zapornych) nechat beze zmeny
                        if ($bunka !== '' && in_array($bunka[0], ['=', '+', '-', '@'], true) && !is_numeric($bunka)) {
                            $bunka = "'" . $bunka;
                        }
                        $radek[] = $bunka;
                    }
                    fputcsv($fp, $radek, ';', '"', '');
                }

                fclose($fp);
            }
        ));

    }

    public function setCustomHtml($html) {
        $this->customHtml = $html;
    }

    // OMEZENI: filtr "je rovno / obsahuje" s hodnotou is_null/is_not_null vytvori Nette\Database\SqlLiteral
    // v sql_params. To umi inline rozbalit pouze 'nette_database'. Pro 'doctrine' a 'api' tento konkretni
    // pripad nefunguje (Doctrine binduje ? jako hodnotu, API serializuje params do JSON) - pouzij radne sloupce/filtry.
    public function setDataSourceType($type) {
        $this->dataSourceType = $type;
    }

    public function setApiParams($url, $hash, $check_certificate = true, int $timeout = 120): void {
            $this->apiParams["api_url"] = $url;
            $this->apiParams["api_hash"] = $hash;
            $this->apiParams["api_check_certificate"] = $check_certificate;
            $this->apiParams["api_timeout"] = $timeout;
    }

    public function setHidableColumnsStatus($status) {
        $this->hidableColumns = $status;
    }

    public function csvExport($status) {
        $this->csvExport = $status;
    }

    public function setCompactMode() {
        $this->compactMode = true;
        return $this;
    }

    public function includeJqueryUi($status) {
        $this->includeJqueryUi = $status;
    }

    public function groupBy($groupBy) {

        $this->groupBy = $groupBy;

    }

    public function addQuickFilter($name_internal, $name, $filter_data) {

        $this->quickFilters[$name_internal] = [$name_internal, $name, $filter_data];

        return $this;

    }

    public function showAdvancedSearch($status) {
        $this->toolbarSearchAdvanced = $status;
        return $this;
    }

    // nastavit
    public function setRowsPerPage($options, $default) {

        if(!in_array($default, $options)) { $this->vyvolatChybu("Defaultni hodnota setRowsPerPage neni ve vyberu ({$default})"); }

        $this->per_page_options = $options;
        $this->per_page = $default;

        return;

    }

    // "vse" pak strankuje po $max radcich, export vseho nad limit skonci chybou 413 (nikdy se tise neorizne)
    public function setMaxRows(?int $max): void {
        $this->maxRows = $max;
    }

    // return instance of Column by col key
    public function getColumn($col) {

        return isset($this->list["columns"][$col])?$this->list["columns"][$col]:false;

    }

    // return instance of Column
    public function addColumn($col, $type, $name, $format = null): Column {

        $column = new Column($type, $col, $name, $format);
        $this->list["columns"][$col] = $column;

        return $column;

    }

    // povolit razeni podle sloupce, ktery neni v addColumn (napr. skryty sloupec, alias v SELECT, atd.)
    // sloupec musi realne existovat v SQL, jinak dotaz selze
    public function addSortableColumn($col) {

        $this->allowedExtraSortColumns[$col] = true;

        return $this;

    }

    // spoleha na to, ze je k dispozici id
    public function addButton($name, $link, $css_class = '', $params = []): Button {

        $button = new Button($name, $link, $css_class, $params);
        $this->list["buttons"][] = $button;

        return $button;

    }


    // $show_alert_on_confirm = false u akci, ktere rovnou presmerovavaji (vraci 'presmerovani') - hlaska o spusteni tam nema smysl
    public function addSimpleAction($name, $link, $show_alert_on_confirm = true) {
        $this->list["group_actions"][] = (object)['name' => $name, 'link' => $link, 'show_alert_on_confirm' => (bool) $show_alert_on_confirm];
    }


    // rucne dodany pocet zaznamu - pokud je nastaven, prepare() neprovadi automaticky COUNT dotaz
    // (pozor: u groupBy musi hodnota odpovidat poctu skupin)
    public function setSqlItemCount(?int $cnt): void {
        $this->sql_item_count = $cnt;
    }

    public function setSql($sql, $params = []) {

        if(strpos($sql, "*") !== false) {

            // pokud obsahuje zastupny znak, tak pro nase dalsi fungovani ty sloupce potrebujeme exaktne -> doplnit do sql
            $parser = new \PHPSQLParser\PHPSQLParser();
            $parsed = $parser->parse($sql);

            // jsou dve moznosti - je to z hlavni tabulky a nebo to je z jine tabulky
            foreach($parsed["SELECT"] as $col) {

                if(strpos($col["base_expr"], "*") !== false) {
                    if(strpos($col["base_expr"], ".") !== false) {
                        $info_tabulka = explode(".", $col["base_expr"]);
                        $tabulka =  $info_tabulka[0];
                    } else {
                        $tabulka = $parsed["FROM"][0]["table"];
                    }

                    if($this->dataSourceType == 'nette_database') {
                        $sloupce = $this->database->query('SHOW COLUMNS FROM ' . $tabulka)->fetchAssoc('Field');
                    } elseif($this->dataSourceType == 'doctrine') {
                        $sloupce_sql = $this->database->getConnection()->executeQuery('SHOW COLUMNS FROM ' . $tabulka)->fetchAllAssociative();
                        $sloupce = [];
                        foreach($sloupce_sql as $s) {
                            $sloupce[$s['Field']] = $s;
                        }

                    } elseif($this->dataSourceType == 'api') {

                        $response = $this->zavolatUrl(['query' => 'SHOW COLUMNS FROM ' . $tabulka, 'format' => 'fetch_assoc', 'format_detail' => 'Field']);

                        $sloupce = $response["data"];

                    }

                    $sestavit = [];
                    foreach($sloupce as $sloupec => $dalsi_data) {
                        $sestavit[] = $tabulka.".".$sloupec;
                    }

                    $sql = str_replace($col["base_expr"], implode(",", $sestavit), $sql);


                }


            }


            // overit, jestli jsou vsechny * pryc -> jestli ne, tak hodit chybu se kterou se nepocitalo
            if(strpos($sql, "*") !== false) {
                $this->vyvolatChybu("V SQL je uveden zastupny zank '*', ale parser si neporadil s jeho zpracovanim");
            }

        }

        // provest kontroly, zda neobsahuje razeni, limit apod.
        if(strpos($sql, "ORDER BY") !== false) {
            $this->vyvolatChybu("V SQL nemuze byt ORDER BY cast - list ji provadi automaticky dle nastaveni");
        }

        if(strpos($sql, "LIMIT") !== false) {
            $this->vyvolatChybu("V SQL nemuze byt LIMIT cast - list ji provadi automaticky dle nastaveni");
        }

        if(strpos($sql, "OFFSET") !== false) {
            $this->vyvolatChybu("V SQL nemuze byt OFFSET cast - list ji provadi automaticky dle nastaveni");
        }

        $this->list["sql"] = $sql;
        // klice pole (napr. z $_GET) by Nette vlozila do dotazu jako SQL; IN (?) klice nepotrebuje
        $this->list["sql_params"] = array_map(fn($p) => is_array($p) ? array_values($p) : $p, $params);

    }

    // pouziva se pri data source api
    private function zavolatUrl($post_params = [])
    {

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $this->apiParams["api_url"]);
        // vynutit minimalne TLS 1.2 (drive bylo natvrdo CURLOPT_SSLVERSION = 4, coz je zastarale TLS 1.0)
        curl_setopt($curl, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);

        // overeni certifikatu dle setApiParams() - vychozi je true (zapnuto)
        $overitCert = !isset($this->apiParams["api_check_certificate"]) || $this->apiParams["api_check_certificate"];
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, $overitCert ? 2 : 0);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, $overitCert);
        // timeout dle setApiParams() - vychozi 120 s (drive bylo natvrdo 1800 s = 30 min)
        curl_setopt($curl, CURLOPT_TIMEOUT, $this->apiParams["api_timeout"] ?? 120);

        curl_setopt($curl, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));


        // Set the request to POST
        curl_setopt($curl, CURLOPT_POST, true);

        // pridat vzdy hash
        $post_params['hash'] = $this->apiParams["api_hash"];

        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($post_params));

        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

        $data = curl_exec($curl);
        curl_close($curl);

        if($this->debug === true) {
            dump($data);
        }

        $data = json_decode($data, true);

        return $data;
    }


    public function setDefaultSort($sort_query) {

        $way = "ASC";

        $vyraz = explode(" ", $sort_query);

        if(isset($vyraz[1])) {
            $way = strtoupper($vyraz[1]);
        }

        if(!in_array($way, ['ASC', 'DESC'], true)) {
            $way = 'ASC';
        }

        $this->list["sql_sort"] = $vyraz[0];
        $this->list["sql_sort_way"] = $way;

    }

    public function showToolbarSearch($rozsireny_rezim = false) {
        $this->toolbarSearch = true;
        $this->toolbarSearchAdvanced = $rozsireny_rezim;
    }

    public function hideToolbarSearch() {
        $this->toolbarSearch = false;
        $this->toolbarSearchAdvanced = false;
    }

    public function showSimpleSearch($status) {
        $this->toolbarSearch = $status;
        return $this;
    }


    private function overitRychlyFiltr() {

        // scoped parametr komponenty - kazdy list ma sveho quick-filtra nezavisle
        $quickFilter = $this->getParameter('quickfilter');

        // pole misto retezce (quickfilter[]=x) nelze pouzit jako klic - skoncilo by TypeError
        if(!is_scalar($quickFilter)) {
            $quickFilter = null;
        }

        if($quickFilter !== null) {

            if(!isset($this->quickFilters[$quickFilter])) {
                $this->vyvolatChybu("Rychlý filtr '".$quickFilter."' není definován");
            }

            // nacist si, jaky je to filtr
            $filtry = $this->quickFilters[$quickFilter];

            // vlozi se do parametru ktere se spojuji s get parametry -> neni tak potreba delat reload
            foreach($filtry[2] as $klic => $parametry) {

                $this->internalParameters["stype"][$klic] = $parametry[0];
                $this->internalParameters["s"][$klic] = $parametry[1];

            }


        }

    }

    // disableFilter() a nabidka selectu plati i pro parametry z URL, nejen ve formulari.
    // Hodnoty aktivniho rychleho filtru urcil vyvojar a odkazy na razeni a stranky je do URL opisuji - ty projdou vzdy.
    private function omezitFiltryZUrl(array $parameters): array
    {
        if(!is_array($parameters['s'] ?? null) || !is_array($parameters['stype'] ?? null)) {
            return $parameters;
        }

        foreach($this->list["columns"] as $klic => $col) {

            $hodnota = $parameters['s'][$klic] ?? '';
            $operator = $parameters['stype'][$klic] ?? '';

            $rychly_s = $this->internalParameters['s'][$klic] ?? null;
            $rychly_stype = $this->internalParameters['stype'][$klic] ?? null;
            if(is_scalar($rychly_s) && $hodnota === (string)$rychly_s && $operator === $rychly_stype) {
                continue;
            }

            $povoleno = $col->filter;
            if($povoleno && $col->filter_type === 'select') {
                $povoleno = $operator === $col->filter_mode
                    && is_scalar($hodnota)
                    && ($hodnota === '' || array_key_exists((string)$hodnota, $col->filter_data));
            }

            if(!$povoleno) {
                unset($parameters['s'][$klic], $parameters['stype'][$klic]);
            }

        }

        // prazdne pole by v array_merge prepsalo rychly filtr
        if($parameters['s'] === []) {
            unset($parameters['s'], $parameters['stype']);
        }

        return $parameters;
    }

    public function defaultHideSearch($status) {
        $this->defaultHideSearch = $status;    
    }

    public function render(): void
    {
        if(!$this->prepared) {
            $this->prepare();
            $this->prepared = true;
        }

        // klasicke vykresleni
        $this->template->render(__DIR__ . '/list.latte');

    }

    private function prepare(): void
    {

        // reset pro vice listu / chyba
        //$this->list["sql_params"] = [];

        $this->overitRychlyFiltr();

        // vnitrni kontrola, pokud jsou sirky tak jesli soucet je 100
        $nastaveno_cislo =0;

        foreach(array_merge($this->list["columns"], $this->list["buttons"]) as $col) {
            $nastaveno_cislo = $nastaveno_cislo+$col->width;
        }

        $ma_byt = 100;
        if(count($this->list["group_actions"]) > 0) {
            $ma_byt = 98;
        }

        if($nastaveno_cislo > 0 && $nastaveno_cislo != $ma_byt) {
            $this->vyvolatChybu("List je spatne nastaven, soucet sirek je ".$nastaveno_cislo."%, ma byt ".$ma_byt."%");
        }


        $this->template->defaultHideSearch = $this->defaultHideSearch;

        $this->template->customHtml = $this->customHtml;

        // CSRF token pro hromadne akce (AJAX $.post v list.latte)
        $this->template->csrfToken = $this->getCsrfToken();


        $this->template->quickFilters = $this->quickFilters;

        $this->template->rowClass = $this->rowClass;

        $this->template->columns = $this->list["columns"];

        $this->template->hidableColumns = $this->hidableColumns;



        $sql = $this->list["sql"];

        // zavislost uvedena v composer json DigionListu
        $parser = new \PHPSQLParser\PHPSQLParser();
        $parsed = $parser->parse($sql);

        $alias = [];
        foreach($parsed["SELECT"] as $col) {

            if($col["alias"] != false) {

                // pokud je to funkce, vyuzit vlastni rozparsovani
                // otestovano na CONCAT
                if($col['expr_type'] == 'function') {

                    $casti = [];
                    foreach($col['sub_tree'] as $cast) {
                        $casti[] = $cast['base_expr'];
                    }

                    $alias[$col["alias"]["name"]] = $col["base_expr"].'('.implode(', ', $casti).')';


                } else {
                    $alias[$col["alias"]["name"]] = $col["base_expr"];
                }

            }

        }

        // pouze scoped parametry teto komponenty - zaruci nezavislost vice listu na jedne strance
        $parameters = array_merge($this->internalParameters, $this->omezitFiltryZUrl($this->getParameters()));

        // tvar parametru z URL neni zaruceny (sort[]=x, s=abc, s[col][]=x) - nespravny typ zahodit,
        // jinak zpracovani konci TypeError nebo warningy
        foreach(['sort', 'sort_w'] as $klic) {
            if(isset($parameters[$klic]) && !is_scalar($parameters[$klic])) {
                unset($parameters[$klic]);
            }
        }
        foreach(['s', 'stype'] as $klic) {
            if(!isset($parameters[$klic])) {
                continue;
            }
            if(!is_array($parameters[$klic])) {
                unset($parameters[$klic]);
                continue;
            }
            $parameters[$klic] = array_filter($parameters[$klic], fn($v) => $v === null || is_scalar($v));
        }

        // odstranit veci, ktere si posila Nette protoze by mohlo dojit k zmateni
        if(isset($parameters["action"])) { unset($parameters["action"]); }
        if(isset($parameters["backUrl"])) { unset($parameters["backUrl"]); }


        $this->template->parameters = $parameters;

        // parametry OSTATNICH listu / aplikace na strance - GET submit tohoto formulare by je jinak
        // smazal z URL (HTML GET nahrazuje cely query string poli formulare) a sourozenci by se resetovali
        $this->template->foreignParams = $this->collectForeignParams();

        $this->template->buttons = $this->list["buttons"];
        $this->template->group_actions = $this->list["group_actions"];

        $this->template->compactMode = $this->compactMode;


        // filtrovani - pouzivame stejny scoped set parametru
        $filtrovani_pole = [];


        if(isset($parameters['stype'], $parameters['s'])) {

            // pripravim si vsechny sloupce, ktere tam jsou pod jejich posledni index

            $sloupce_simple = [];
            foreach($parsed['SELECT'] as $sloupec) {

                if(is_array($sloupec['alias'])) { continue; } // ty jsou samostatne

                // pokud obsahuje tecku, databazi vime
                if(strpos($sloupec['base_expr'], ".") !== false) {
                    $nazev = explode(".", $sloupec['base_expr']);

                    $sloupce_simple[$nazev[1]] = $nazev[0];
                } else {
                    $sloupce_simple[$sloupec['base_expr']] = $parsed["FROM"][0]["table"];
                }

            }

            $aliasy = $alias;

            //dump($sloupce_simple);
            //dump($alias);

            // projit sloupce, jestli maji mit neco vyplneno
            $filtrovani_pole = [];
            foreach($parameters["s"] as $key => $val) {

                // whitelist sloupcu - filtrovat lze jen podle definovanych sloupcu
                if(!array_key_exists($key, $this->list["columns"])) {
                    continue;
                }

                if(!isset($parameters["stype"][$key])) {
                    continue;
                }

                $type = $parameters["stype"][$key];

                // whitelist operatoru - ochrana proti injection pres $_GET['stype']
                if(!in_array($type, self::$allowedFilterOperators, true)) {
                    continue;
                }

                if($val === "" && !in_array($type, ["is_empty", "is_not_empty"])) { continue; }

                $val = trim((string)$val);

                $filtrovani_pole[$key] = [$key, $type, $val];


            }

            //dump($filtrovani_pole);
            $this->filter = $filtrovani_pole;


            // otestovat, zda se uz v sql filtruje a podle toho rozhodnout
            $where_obsahovalo = false;
            if(count($filtrovani_pole) > 0) {

                if(strpos($sql, "WHERE") !== false) {
                    $where_obsahovalo = true;
                } else {
                    $sql = $sql." WHERE ";
                }

            }

            // projit znova a udelat podminky pro kazdy sloupec, ktery ma nejaky aktivni filtr
            $f = 0;
            foreach($filtrovani_pole as $filtr) {

                $vlastni_zapis = false;

                $prvni = false;
                $posledni = false;
                if($f === 0) { $prvni = true; }
                if($f == count($filtrovani_pole)) { $posledni = true;}

                $hodnota = $filtr[2];

                // zjistit originalni vyraz v sql
                $sloupec_alias = $filtr[0];

                // pokud je to alias
                if(isset($alias[$sloupec_alias])) {
                    $sloupec_original = $alias[$sloupec_alias];
                } elseif(isset($sloupce_simple[$sloupec_alias])) {
                    // mam nazev sloupce, ale ten se uvadi bez tabulk -> musim si ze selectu zjistit, k cemu patri
                    $sloupec_original = $sloupce_simple[$sloupec_alias].".".$sloupec_alias;
                } elseif(strpos($sloupec_alias, ".") !== false) {
                    // sloupec uz je kvalifikovany tabulkou (napr. "produkt.nazev") - pouzit primo
                    $sloupec_original = $sloupec_alias;
                } else {
                    // sloupec je registrovany pres addColumn, ale v SQL listu vubec neni. Driv se
                    // slozil nesmyslny vyraz ".sloupec" a dotaz spadl na SQL chybe, ze ktere nebylo
                    // poznat, kde je problem - radeji rovnou rict, co chybi.
                    $this->vyvolatChybu("Podle sloupce '".$sloupec_alias."' nelze filtrovat - není v SQL listu (setSql). Doplň ho do SELECT, nebo u sloupce zavolej disableFilter().");
                }

                // fix pro id, protoze to maji vsechny tabulky a explicitne se malokdy uvadi
                if($sloupec_original == "id") {
                    $sloupec_original = $parsed["FROM"][0]["table"].".id";
                }

                // pridame porovnani
                if($filtr[1] == "same") {
                    if(in_array($hodnota,['is_null', 'is_not_null'])) {

                        $operator = "?";
                        $hodnota = new SqlLiteral(strtoupper(str_replace('_', ' ', $hodnota)));

                    } else {
                        $operator = "= ?"; // jen operator - hodnota zustava nezmenena
                    }


                }

                if($filtr[1] == "not_same") {
                    if(in_array($hodnota,['is_null', 'is_not_null'])) {

                        // aby to byla logicka pravda, je potreba to otocit
                        if($hodnota == 'is_null') { $hodnota = 'is_not_null'; } else { $hodnota = 'is_null'; }

                        $operator = "?";
                        $hodnota = new SqlLiteral(strtoupper(str_replace('_', ' ', $hodnota)));

                    } else {
                        $operator = "!= ?"; // jen operator - hodnota zustava nezmenena
                    }


                }

                // Porovnani s '' ma smysl jen u textovych sloupcu. U cisel MySQL prazdny retezec
                // pretypuje na 0 (a "je prazdne" pak hlasilo i radky s hodnotou 0), u datumu ho
                // ve striktnim rezimu rovnou odmitne (1525 Incorrect DATETIME value). Jinde tedy
                // prazdna hodnota = jedine NULL.
                $textovy_sloupec = isset($this->list["columns"][$filtr[0]])
                    && $this->list["columns"][$filtr[0]]->type === Column::TYPE_TEXT;

                // is_not_empty
                if($filtr[1] == "is_empty") {
                    $vlastni_zapis_txt = $textovy_sloupec
                        ? "(".$sloupec_original." IS NULL OR ".$sloupec_original." = '')"
                        : "(".$sloupec_original." IS NULL)";
                    $vlastni_zapis = true;
                }

                if($filtr[1] == "is_not_empty") {
                    $vlastni_zapis_txt = $textovy_sloupec
                        ? "(".$sloupec_original." IS NOT NULL AND ".$sloupec_original." != '')"
                        : "(".$sloupec_original." IS NOT NULL)";
                    $vlastni_zapis = true;
                }



                if($filtr[1] == "like") {

                    // pokud je hodnota is_null nebo is_not_null, meni se chovani
                    if(in_array($hodnota,['is_null', 'is_not_null'])) {

                        $operator = "?";
                        $hodnota = new SqlLiteral(strtoupper(str_replace('_', ' ', $hodnota)));

                    } else {
                        $operator = "LIKE ?";
                        $hodnota = '%'.$hodnota.'%';
                    }

                }

                if($filtr[1] == "not_like") {

                    // pokud je hodnota is_null nebo is_not_null, meni se chovani
                    if(in_array($hodnota,['is_null', 'is_not_null'])) {

                        $operator = "?";
                        $hodnota = new SqlLiteral(strtoupper(str_replace('_', ' ', $hodnota)));

                    } else {

                        $operator = "NOT LIKE ?";
                        $hodnota = '%' . $hodnota . '%';

                    }

                }

                if($filtr[1] == "smaller_equal") {
                    $operator = "<= ?";
                }

                if($filtr[1] == "smaller") {
                    $operator = "< ?";
                }

                if($filtr[1] == "bigger_equal") {
                    $operator = ">= ?";
                }

                if($filtr[1] == "bigger") {
                    $operator = "> ?";
                }


                if($filtr[1] == "special_date") {
                    $h = explode("||", $hodnota);

                    // pokud nevyplnim jednu stranu datumu, beru mezni hodnoty
                    if($h[0] == "") {
                        $h[0] = '1970-01-01';
                    }

                    if(!isset($h[1]) || $h[1] == "") {
                        $h[1] = '2099-01-01';
                    }


                    $operator = ">= ? AND ".$sloupec_original." <= ?";
                    // pridat jeste jednu hodnotu -> protoze neni
                    $this->list["sql_params"][] = $h[0];
                    $this->list["sql_params"][] = $h[1];
                }




                // vytvorit SQL zapis podminky
                $pridat = "";
                if($prvni == false or $where_obsahovalo == true) { $pridat = " AND "; }

                if($vlastni_zapis === true) {
                    $sql_filtr = $pridat.$vlastni_zapis_txt;
                } else {
                    $sql_filtr = $pridat.$sloupec_original." ".$operator;
                }


                $sql = $sql.$sql_filtr;


                // hodnotu pridame do parametru pro filtrovani - pro vsechny krome specialnich typu
                if($filtr[1] != "special_date" && $vlastni_zapis != true) {
                    $this->list["sql_params"][] = $hodnota;
                }

                $f++;

            }

        }


        $this->template->filtrovani = $filtrovani_pole;


        // s filtrama uz muzu vyresit strankovani
        // strankovani
        $this->template->list = $this;

        $paginator = new \Nette\Utils\Paginator;

        // GROUP BY pridame pred vypoctem poctu, aby strankovani odpovidalo realnemu poctu radku
        if($this->groupBy) {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }

        // pocet zaznamu pro strankovani - bud rucne dodany pres setSqlItemCount, nebo spocitany dotazem
        if($this->sql_item_count !== null) {
            // vyvojar dodal pocet sam -> setrime jeden COUNT dotaz
            $pocet = $this->sql_item_count;
        } else {
            // COUNT pres subquery - robustni vuci JOINum (vc. duplicitnich nazvu sloupcu), GROUP BY, aliasum i slozitym WHERE
            $sql_strankovani = $this->sestavitCountDotaz($sql);
            $this->overitPocetParametru($sql_strankovani);

            if($this->dataSourceType == 'nette_database') {
                $pocet = $this->database->query($sql_strankovani, ...$this->list["sql_params"])->fetchField();
            } elseif($this->dataSourceType == 'doctrine') {
                $pocet = $this->database->getConnection()->executeQuery($sql_strankovani, $this->list["sql_params"])->fetchOne();
            } elseif($this->dataSourceType == 'api') {
                $response = $this->zavolatUrl(['query' => $sql_strankovani, 'query_params' => $this->list["sql_params"], 'format' => 'fetch_field']);
                $pocet = $response["data"];
            }
        }

        // validace stranky - syrovy vstup z URL by jinak shodil aritmetiku (TypeError u nečíselné hodnoty)
        // nebo nafoukl range() pri vypoctu kroku (page=999999 = ~1M prvku v pameti)
        $page = (int) $this->getParameter("page");
        if ($page < 1) { $page = 1; }

        // sestavit jednoznacny klic abych poznal o jaky jde list
        // uniqueId (ne name) - zanorene listy maji shodne name, klic by se jim v session prekryval
        $klic = $this->getPresenter()->getName().':'.$this->getUniqueId();

        // perzistence poctu na stranku - Nette session sekce misto raw $_SESSION
        $perPageSession = $this->getPresenter()->getSession(self::SESSION_SECTION);

        // pokud prisel parametr per_page, tak zmenit (uzivatel rucne nastavuje)
        if(isset($parameters['pocet_na_stranku_potvrdit'])) {
            // validace proti nabidce - jinak by sel pres URL poslat napr. per_page=99999999 (obri dotaz)
            $zvoleno = $parameters["per_page"] ?? null;
            if(in_array($zvoleno, $this->per_page_options)) {
                $this->per_page = $zvoleno;
                $perPageSession->set($klic, $this->per_page);
            } else {
                $this->per_page = min($this->per_page_options);
            }
        } else {

            // pokud neprislo rucni potvrzeni poctu na stranku tak to vzit ze session
            $ulozene = $perPageSession->get($klic);
            if($ulozene !== null && in_array($ulozene, $this->per_page_options)) {
                $this->per_page = $ulozene;
            } else {
                $this->per_page = min($this->per_page_options);
            }

        }

        // zobrazeni vsech zaznamu - bez LIMIT; paginator dostane realny pocet (1 stranka)
        $zobrazit_vse = ($this->per_page === 'all');
        if($zobrazit_vse) {
            $this->per_page = max((int)$pocet, 1);
            if($this->maxRows !== null && $pocet > $this->maxRows) {
                $this->per_page = $this->maxRows;
                $zobrazit_vse = false;
            }
        }

        if(isset($this->list['export_all']) && $this->maxRows !== null && $pocet > $this->maxRows) {
            $this->getPresenter()->error('Export je omezen na '.$this->maxRows.' řádků, výběr jich má '.$pocet.'. Zužte ho filtrem.', 413);
        }

        $this->template->pocet_radku_celkem = $pocet;
        $paginator->setItemCount($pocet); // celkový počet článků
        $paginator->setItemsPerPage($this->per_page); // počet položek na stránce
        $paginator->setPage($page); // číslo aktuální stránky

        // prevzit oriznutou stranku z paginatoru (clamp do [firstPage, lastPage]) - pouziva se nize i v sablone
        $page = $paginator->getPage();


        // spoticat pocet kroku
        if ($paginator->pageCount < 2) {
            $steps = array($page);

        } else {
            $arr = range(max($paginator->firstPage, $page - 3), min($paginator->lastPage, $page + 3));
            $count = 4;
            $quotient = ($paginator->pageCount - 1) / $count;
            for ($i = 0; $i <= $count; $i++) {
                $arr[] = round($quotient * $i) + $paginator->firstPage;
            }
            sort($arr);
            $steps = array_values(array_unique($arr));
        }


        $this->template->steps = $steps;


            $this->template->paginator = $paginator;


        // z $parameters - tam uz je overeny tvar (viz vyse)
        $sloupec_razeni = $parameters['sort'] ?? null;
        $sloupec_razeni_smer = strtoupper((string)($parameters['sort_w'] ?? ''));

        // whitelist smeru razeni - ochrana proti SQL injection pres $_GET['sort_w']
        if(!in_array($sloupec_razeni_smer, ['ASC', 'DESC'], true)) {
            $sloupec_razeni_smer = 'ASC';
        }

        // whitelist sloupce razeni - povolen pouze sloupec z addColumn nebo explicitne pres addSortableColumn
        if($sloupec_razeni) {
            $is_registered = array_key_exists($sloupec_razeni, $this->list["columns"]) && $this->list["columns"][$sloupec_razeni]->sort;
            $is_extra_sortable = array_key_exists($sloupec_razeni, $this->allowedExtraSortColumns);
            if(!$is_registered && !$is_extra_sortable) {
                // neznamy sloupec - ignorovat misto shozeni, spadneme na default razeni
                $sloupec_razeni = null;
            }
        }


        // razeni uzivatelske
        if($sloupec_razeni) {
            // pokud je to sloupec z addColumn, pouzijeme jeho ->col (muze se lisit od aliasu)
            // pokud je to extra sortable (neni v addColumn), pouzijeme primo nazev - uz je whitelisted
            if(array_key_exists($sloupec_razeni, $this->list["columns"])) {
                $sql_sloupec_razeni = $this->list["columns"][$sloupec_razeni]->col;
            } else {
                $sql_sloupec_razeni = $sloupec_razeni;
            }

            $sql = $sql." ORDER BY ".$sql_sloupec_razeni." ".$sloupec_razeni_smer;

        } elseif(isset($this->list["sql_sort"])) {

            // razeni defaultni v seznamu
            if(isset($this->list["sql_sort"])) {

                $sql_sort_original = $this->list["sql_sort"];

                // pokud radime podle id, tak to prefixovat hlavni tabulkou
                if($this->list["sql_sort"] == 'id') {
                    $this->list["sql_sort"] = $parsed["FROM"][0]["table"].'.id';
                }

                $sql = $sql." ORDER BY ".$this->list["sql_sort"]." ".$this->list["sql_sort_way"];

                // v tomto pripade to pridam do parametru, aby se to spravne seradilo
                $this->template->parameters["sort"] = $sql_sort_original;
                $this->template->parameters["sort_w"] = $this->list["sql_sort_way"];

            }

            // musim to vlozit do parametru, aby se podle toho ridili dalsi odkazy atd.
            // sice by se to radilo i bez toho ale proc? jeste promyslet

        }

        // export vseho nebo uzivatelske "zobrazit vse" - bez LIMIT (drive magicke 9999999999)
        if(isset($this->list['export_all']) || $zobrazit_vse) {

        } else {
            $sql = $sql." LIMIT ".$paginator->getLength()." OFFSET ".$paginator->getOffset();
        }




        $this->overitPocetParametru($sql);

        if($this->dataSourceType == 'nette_database') {
            $rows = $this->database->query($sql, ...$this->list["sql_params"])->fetchAll();
        } elseif($this->dataSourceType == 'doctrine') {
            $rows = $this->database->getConnection()->executeQuery($sql, $this->list["sql_params"])->fetchAllAssociative();
        } elseif($this->dataSourceType == 'api') {

            $response = $this->zavolatUrl(['query' => $sql, 'query_params' => $this->list["sql_params"], 'format' => 'fetch_all']);

            $rows = $response["data"];

        }

        $this->template->rows = $rows;

        // jako posledni, aby vse jiz bylo nastaveno
        $this->template->digionList = $this;

    }


    public function setRowClass($callback) {

        $this->rowClass = $callback;

    }

    // vola se ze sablony pri exportnim renderu - sber hodnot bunek pro CSV
    public function addExportCell($id, $col, $value): void {
        $this->exportData[$id][$col] = $value;
    }

    // vrati (pripadne vygeneruje) CSRF token ulozeny v Nette session sekci tohoto listu
    public function getCsrfToken(): string {
        $section = $this->getPresenter()->getSession(self::SESSION_SECTION);
        $token = $section->get('csrfToken');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(16));
            $section->set('csrfToken', $token);
        }
        return $token;
    }

    // overeni CSRF tokenu - volá handler hromadné akce: $datagrid->verifyToken($request->getPost('_sec'))
    public function verifyToken(?string $token): bool {
        $stored = $this->getPresenter()->getSession(self::SESSION_SECTION)->get('csrfToken');
        return is_string($stored) && is_string($token) && hash_equals($stored, $token);
    }

    // posbira parametry, ktere NEPATRI tomuto listu (jine listy, persistentni parametry aplikace),
    // aby je odeslani GET formulare tohoto listu nevymazalo z URL - viz multi-instance
    private function collectForeignParams(): array {
        $out = [];
        // uniqueId = plna cesta komponenty (u listu primo pod presenterem == name) -> spolehlivy prefix vlastnich parametru
        $prefix = $this->getUniqueId() . '-';
        $skip = ['do' => true, 'action' => true, 'presenter' => true];
        foreach ($this->getPresenter()->getRequest()->getParameters() as $key => $value) {
            $key = (string)$key;
            // vynechat vlastni parametry (resi je tento formular sam) a Nette interni klice (_fid, ...)
            if (isset($skip[$key]) || $key === '' || $key[0] === '_' || str_starts_with($key, $prefix)) {
                continue;
            }
            $this->flattenParam($key, $value, $out);
        }
        return $out;
    }

    // rekurzivni rozbaleni parametru na ploche dvojice nazev => hodnota pro skryta pole formulare
    // (zvlada libovolne zanoreni pole: s[col][sub] => val)
    private function flattenParam(string $name, $value, array &$out): void {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->flattenParam($name . '[' . $k . ']', $v, $out);
            }
        } else {
            $out[$name] = (string)$value;
        }
    }

    // najde pozici hlavniho (top-level) klicoveho slova FROM - ignoruje vyskyty v zavorkach,
    // v retezcich a v identifikatorech. Slouzi k odolnemu sestaveni COUNT dotazu.
    private function findMainFromPos(string $sql): ?int {
        $len = strlen($sql);
        $depth = 0;
        $quote = null; // aktivni uvozovka: ' " `
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];

            if ($quote !== null) {
                // escape zpetnym lomitkem (jen v ' a ")
                if ($ch === '\\' && $quote !== '`') { $i += 2; continue; }
                if ($ch === $quote) {
                    // zdvojena uvozovka = escapovany znak, ne konec retezce
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) { $i += 2; continue; }
                    $quote = null;
                }
                $i++;
                continue;
            }

            if ($ch === "'" || $ch === '"' || $ch === '`') { $quote = $ch; $i++; continue; }
            if ($ch === '(') { $depth++; $i++; continue; }
            if ($ch === ')') { $depth--; $i++; continue; }

            if ($depth === 0 && ($ch === 'f' || $ch === 'F') && strtoupper(substr($sql, $i, 4)) === 'FROM') {
                $before = $i === 0 ? ' ' : $sql[$i - 1];
                $after = ($i + 4 < $len) ? $sql[$i + 4] : ' ';
                $okBefore = !ctype_alnum($before) && $before !== '_';
                $okAfter = !ctype_alnum($after) && $after !== '_';
                if ($okBefore && $okAfter) {
                    return $i;
                }
            }

            $i++;
        }
        return null;
    }

    // sestavi COUNT dotaz odolny vuci JOINum s duplicitnimi nazvy sloupcu (napr. SELECT * pres dve tabulky s 'id').
    // Misto puvodniho seznamu sloupcu pouzije "SELECT 1" - duplicitni nazvy uz nevadi a pocet radku/skupin sedi.
    // U DISTINCT (nebo kdyz se FROM nepodari najit) zachova puvodni SELECT, aby pocet zustal spravny.
    private function sestavitCountDotaz(string $sql): string {
        $jeDistinct = (bool)preg_match('/^\s*SELECT\s+DISTINCT(ROW)?\b/i', $sql);
        $fromPos = $this->findMainFromPos($sql);

        // zastupny znak ? pred FROM: zkracenim by zmizel, jeho parametr ale ne -> prebytecna hodnota by se dostala do SQL
        $maParametr = $fromPos !== null && strpos(substr($sql, 0, $fromPos), '?') !== false;

        if (!$jeDistinct && $fromPos !== null && !$maParametr) {
            $vnitrni = 'SELECT 1 ' . substr($sql, $fromPos);
        } else {
            $vnitrni = $sql;
        }

        return "SELECT COUNT(*) FROM (" . $vnitrni . ") AS _count_table";
    }

    // Nette prebytecny textovy parametr nehlasi jako chybu, ale vlozi ho do dotazu jako SQL.
    // Retezce a komentare se preskakuji stejne jako v Nette\Database\SqlPreprocessor. Doctrine si pocet hlida sama.
    private function overitPocetParametru(string $sql): void {
        if($this->dataSourceType == 'doctrine') { return; }

        preg_match_all('~\'[^\']*+\'|"[^"]*+"|/\*.*?\*/|--[^\n]*|(\?)~s', $sql, $nalezeno);
        $ocekavano = count(array_filter($nalezeno[1]));
        $predano = count($this->list["sql_params"]);

        if($ocekavano !== $predano) {
            $this->vyvolatChybu("Počet zástupných znaků v SQL (".$ocekavano.") neodpovídá počtu parametrů (".$predano.")");
        }
    }

    public static function vyvolatChybu($chyba) {
        throw new \Exception($chyba);
    }


}
