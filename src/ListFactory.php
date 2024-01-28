<?php
namespace Digioncz\Datagrid;
use Nette\Application\UI\Control;
use Nette\Database\SqlLiteral;

class ListFactory extends Control
{

    private $debug = false;

    public $list;
    public $per_page_options = [10, 100, 1000, 'all'];
    public $per_page = 10;

    public $quickFilters = [];

    public $rowClass;
    public $filter = []; // pokud jsou nejake filtry aktivni

    public $toolbarSearch = false;
    public $toolbarSearchAdvanced = false;
    public $simpleSearch = false;
    public $includeJqueryUi = false;
    public $groupBy = false;
    public $csvExport = false;

    public $sql_item_count = null;
    public $customHtml = '';

    public $hidableColumns = false;

    public $defaultHideSearch = false;

    public $compactMode = false;

    /** @var \Nette\Database\Context */
    public $database;

    public $sessionsSection;

    private $internalParameters = [];
    private $apiParams = [];

    private $dataSourceType = 'nette_database';

    public function __construct($database) {

        $this->database = $database;

        $this->monitor('Nette\Application\UI\Presenter');

        $this->list["columns"] = [];
        $this->list["buttons"] = [];
        $this->list["group_actions"] = [];

        // todo vymyslet lepsi zpusob ale autorizovat se proti ostatnim skirptum apod?
        $_SERVER["DIGIONLIST"] = true;

    }

    protected function attached($obj) : void
    {
        parent::attached($obj);
        $this->list['obj'] = $obj;
    }

    public function handleExport($data) {

        // parametr data se vyuziva na porovnani
        if($data == 'all') {
            $this->list['export_all'] = $data;
        }

        $this->prepare('export');

        $this->template->export = true;

        $this->template->render(__DIR__ . '/export.latte');


        $head = [];
        foreach($this->list["columns"] as $col) {
            $head[] = $col->name;
        }

        // debug
        /*
        dump("csv hlavicka:");
        dump($head);
        dump($this->list["columns"]);
        dump("csv data:");
        dump($_POST["export"]);
        */

        $this->export($head, $_POST["export"]);

        exit;

    }

    public function setCustomHtml($html) {
        $this->customHtml = $html;
    }

    public function setDataSourceType($type) {
        $this->dataSourceType = $type;
    }

    public function setApiParams($url, $hash, $check_certificate = true) {
            $this->apiParams["api_url"] = $url;
            $this->apiParams["api_hash"] = $hash;
            $this->apiParams["api_check_certificate"] = $check_certificate;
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

    // return instance of Column by col key
    public function getColumn($col) {

        return isset($this->list["columns"][$col])?$this->list["columns"][$col]:false;

    }

    // return instance of Column
    public function addColumn($col, $type, $name, $format = null) {

        $column = new Column($this->database, $type, $col, $name, $format);
        $this->list["columns"][$col] = $column;

        return $column;

    }

    // spoleha na to, ze je k dispozici id
    public function addButton($name, $link, $css_class = '', $params = []) {

        $button = new Button($this->database, $name, $link, $css_class, $params);
        $this->list["buttons"][] = $button;

        return $button;

    }


    public function addSimpleAction($name, $link) {
        $this->list["group_actions"][] = (object)['name' => $name, 'link' => $link];
    }


    public function setSqlItemCount($cnt) {
        //$this->vyvolatChybu("setSqlItemCount bylo zruseno -> nepouzivat");
        $this->sql_item_count = $cnt;
    }

    public function setSql($sql, $params = []) {

        if(is_int(strpos($sql, "*"))) {

            // pokud obsahuje zastupny znak, tak pro nase dalsi fungovani ty sloupce potrebujeme exaktne -> doplnit do sql
            $parser = new \PHPSQLParser\PHPSQLParser();
            $parsed = $parser->parse($sql);

            // jsou dve moznosti - je to z hlavni tabulky a nebo to je z jine tabulky
            foreach($parsed["SELECT"] as $col) {

                if(is_int(strpos($col["base_expr"], "*"))) {
                    if(is_int(strpos($col["base_expr"], "."))) {
                        $info_tabulka = explode(".", $col["base_expr"]);
                        $tabulka =  $info_tabulka[0];
                    } else {
                        $tabulka = $parsed["FROM"][0]["table"];
                    }

                    if($this->dataSourceType == 'nette_database') {
                        $sloupce = $this->database->query('SHOW COLUMNS FROM ' . $tabulka)->fetchAssoc('Field');
                    } elseif($this->dataSourceType == 'doctrine') {
                        $sloupce_sql = $this->database->getConnection()->executeQuery('SHOW COLUMNS FROM ' . $tabulka)->fetchAllAssociative();
                        \Tracy\Debugger::barDump($sloupce_sql);
                        $sloupce = [];
                        foreach($sloupce_sql as $s) {
                            $sloupce[$s['Field']] = $s;
                        }

                    } elseif($this->dataSourceType == 'api') {

                        $response = $this->zavolatUrl(['query' => 'SHOW COLUMNS FROM ' . $tabulka, 'format' => 'fetch_assoc', 'format_detail' => 'Field']);

                        $sloupce = $response["data"];

                    }

                    \Tracy\Debugger::barDump($sloupce);

                    $sestavit = [];
                    foreach($sloupce as $sloupec => $dalsi_data) {
                        $sestavit[] = $tabulka.".".$sloupec;
                    }

                    $sql = str_replace($col["base_expr"], implode(",", $sestavit), $sql);


                }


            }


            // overit, jestli jsou vsechny * pryc -> jestli ne, tak hodit chybu se kterou se nepocitalo
            if(is_int(strpos($sql, "*"))) {
                $this->vyvolatChybu("V SQL je uveden zastupny zank '*', ale parser si neporadil s jeho zpracovanim");
            }

        }

        // provest kontroly, zda neobsahuje razeni, limit apod.
        if(is_int(strpos($sql, "ORDER BY"))) {
            $this->vyvolatChybu("V SQL nemuze byt ORDER BY cast - list ji provadi automaticky dle nastaveni");
        }

        if(is_int(strpos($sql, "LIMIT"))) {
            $this->vyvolatChybu("V SQL nemuze byt LIMIT cast - list ji provadi automaticky dle nastaveni");
        }

        if(is_int(strpos($sql, "OFFSET"))) {
            $this->vyvolatChybu("V SQL nemuze byt OFFSET cast - list ji provadi automaticky dle nastaveni");
        }

        $this->list["sql"] = $sql;
        $this->list["sql_params"] = $params;

    }

    // pouziva se pri data source api
    private function zavolatUrl($post_params = [])
    {

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $this->apiParams["api_url"]);
        curl_setopt($curl, CURLOPT_SSLVERSION, 4);

        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, 0);
        curl_setopt($curl, CURLOPT_TIMEOUT, 1800);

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
            $way = $vyraz[1];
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

        if(isset($_GET["quick-filter"])) {

            if(!isset($this->quickFilters[$_GET["quick-filter"]])) {
                dump("filtr ".$_GET["quick-filter"]." není definován");
            }

            // nacist si, jaky je to filtr
            $filtry = $this->quickFilters[$_GET["quick-filter"]];

            // vlozi se do parametru ktere se spojuji s get parametry -> neni tak potreba delat reload
            dump($filtry[2]);
            foreach($filtry[2] as $klic => $parametry) {

                $this->internalParameters["stype"][$klic] = $parametry[0];
                $this->internalParameters["s"][$klic] = $parametry[1];

            }


        }

    }

    public function defaultHideSearch($status) {
        $this->defaultHideSearch = $status;    
    }

    public function render(): void
    {
        $this->prepare();

        // klasicke vykresleni
        $this->template->render(__DIR__ . '/list.latte');

    }

    private function prepare($method = 'render')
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


        $this->template->quickFilters = $this->quickFilters;

        $this->template->rowClass = $this->rowClass;

        $this->template->columns = $this->list["columns"];

        $this->template->hidableColumns = $this->hidableColumns;



        $sql = $this->list["sql"];

        // zavislost uvedena v composer json DigionListu
        $parser = new \PHPSQLParser\PHPSQLParser();
        $parsed = $parser->parse($sql);

        \Tracy\Debugger::$maxDepth = 8;
        //dump($parsed);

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

          // musi se spojit parametry samotneho Listu + ty co jdou z presenteru
        $parameters = array_merge($this->internalParameters, $this->getPresenter()->getParameters(), $this->getParameters());


        // odstranit veci, ktere si posila Nette protoze by mohlo dojit k zmateni
        if(isset($parameters["action"])) { unset($parameters["action"]); }
        if(isset($parameters["backUrl"])) { unset($parameters["backUrl"]); }


        $this->template->parameters = $parameters;

        $this->template->buttons = $this->list["buttons"];
        $this->template->group_actions = $this->list["group_actions"];

        $this->template->compactMode = $this->compactMode;


        // filtrovani
        $filtrovani_pole = [];

        $parametry = array_merge($this->internalParameters, $this->getPresenter()->getParameters(), $this->getParameters()); // maji prednost parametry z komponenty


        if(isset($parametry['stype'])) {

            // pripravim si vsechny sloupce, ktere tam jsou pod jejich posledni index

            $sloupce_simple = [];
            foreach($parsed['SELECT'] as $sloupec) {

                if(is_array($sloupec['alias'])) { continue; } // ty jsou samostatne

                // pokud obsahuje tecku, databazi vime
                if(is_int(strpos($sloupec['base_expr'], "."))) {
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
            foreach($parametry["s"] as $key => $val) {

                $type = $parametry["stype"][$key];

                if($val === "" && !in_array($type, ["is_empty", "is_not_empty"])) { continue; }
                
                $val = trim($val);

                $filtrovani_pole[$key] = [$key, $parametry["stype"][$key], $val];


            }

            //dump($filtrovani_pole);
            $this->filter = $filtrovani_pole;


            // otestovat, zda se uz v sql filtruje a podle toho rozhodnout
            $where_obsahovalo = false;
            if(count($filtrovani_pole) > 0) {

                if(is_int(strpos($sql, "WHERE"))) {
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
                } else {
                    // mam nazev sloupce, ale ten se uvadi bez tabulk -> musim si ze selectu zjistit, k cemu patri
                    $sloupec_original = $sloupce_simple[$sloupec_alias].".".$sloupec_alias;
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

                // is_not_empty
                if($filtr[1] == "is_empty") {
                    $vlastni_zapis_txt = "(".$sloupec_original." IS NULL OR ".$sloupec_original." = '')";
                    $vlastni_zapis = true;
                }

                if($filtr[1] == "is_not_empty") {
                    $vlastni_zapis_txt = "(".$sloupec_original." IS NOT NULL OR ".$sloupec_original." != '')";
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

                // zrejme deprecated a mozno odebrat
                if($filtr[1] == "is_null") {
                    $operator = "IS NULL";
                }

                if($filtr[1] == "is_not_null") {
                    $operator = "IS NOT NULL";
                }


                if($filtr[1] == "special_date") {
                    $h = explode("||", $hodnota);

                    // pokud nevyplnim jednu stranu datumu, beru mezni hodnoty
                    if($h[0] == "") {
                        $h[0] = '1970-01-01';
                    }

                    if($h[1] == "") {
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


        // novy pristup - sql vezmu puvodni, vcetne parametru a zmenim jen tu cast selectu
        $sql_part = explode("FROM", $sql);

        // v sql_part 1 je tabulka, pripadne joiny, pripadne where
        $sql_strankovani = "SELECT COUNT(".$parsed["FROM"][0]["table"].".id) FROM ".$sql_part[1];

        // pokud je group by, predelame sql na distnict pro rychlejsi a stejny prubeh
        if($this->groupBy) {
            $sql_strankovani = "SELECT COUNT(DISTINCT(".$this->groupBy.")) FROM ".$sql_part[1];
        }

        \Tracy\Debugger::log($sql_strankovani);
        \Tracy\Debugger::log($this->list["sql_params"]);

        if($this->dataSourceType == 'nette_database') {
            $pocet = $this->database->queryArgs($sql_strankovani, $this->list["sql_params"])->fetchField();
        } elseif($this->dataSourceType == 'doctrine') {  
            $pocet = $this->database->getConnection()->executeQuery($sql_strankovani, $this->list["sql_params"])->fetchOne();
        } elseif($this->dataSourceType == 'api') {

            $response = $this->zavolatUrl(['query' => $sql_strankovani, 'query_params' => $this->list["sql_params"], 'format' => 'fetch_field']);

            $pocet = $response["data"];

        }

        $page = $this->getParameter("page")?$this->getParameter("page"):1;

        // sestavit jednoznacny klic abych poznal o jaky jde list
        // todo pripadne by bylo potreba upravit aby fungovalo vice listu na strance
        $klic = $this->getPresenter()->getName().':'.$this->name;

        // pokud prisel parametr per_page, tak zmenit (uzivatel rucne nastavuje)
        if(isset($parameters['pocet_na_stranku_potvrdit'])) {
            $this->per_page = $parameters["per_page"];
            $_SESSION['digionczDatagrid'][$klic] = $this->per_page;
            //dump("nastavuju do session hodnotu ".$this->per_page);
        } else {

            // pokud neprislo rucni potvrzeni poctu na stranku tak to vzit ze session
            if(isset($_SESSION['digionczDatagrid'][$klic])) {

                // overit, ze je hodnota v nabidce - pokud ne tak nedelat nic
                if(in_array($_SESSION['digionczDatagrid'][$klic], $this->per_page_options)) {
                    //dump("nastaveno na zaklade session");
                    $this->per_page = $_SESSION['digionczDatagrid'][$klic];
                } else {
                    $this->per_page = min($this->per_page_options);
                }

            } else {
                $this->per_page = min($this->per_page_options);
            }

        }

        if($this->per_page == 'all') {
            $this->per_page = 9999999999;
        }

        $this->template->pocet_radku_celkem = $pocet;
        $paginator->setItemCount($pocet); // celkový počet článků
        $paginator->setItemsPerPage($this->per_page); // počet položek na stránce
        $paginator->setPage($page); // číslo aktuální stránky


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


        if($this->groupBy) {
            $sql .= ' GROUP BY ' . $this->groupBy;
        }



        $sloupec_razeni = $this->getParameter('sort');
        $sloupec_razeni_smer = $this->getParameter('sort_w');

        // pokud nechce uzivatel radit, dame defaultni dle nastaveni, opokud je

        if(!$sloupec_razeni) {


        }


        // razeni uzivatelske
        if($sloupec_razeni) {
            // najit si Column kvuli pripadnemu prekladu
            $column = $this->getColumn($sloupec_razeni);
            if(!$column) {
                $this->vyvolatChybu("Konfigurace neodpovida - neznamy sloupec ".$sloupec_razeni);
            }

            $sql = $sql." ORDER BY ".$column->col." ".$sloupec_razeni_smer;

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

        \Tracy\Debugger::barDump($this->template->parameters );

        // pokud se exportuje vse
        if(isset($this->list['export_all'])) {

        } else {
            $sql = $sql." LIMIT ".$paginator->getLength()." OFFSET ".$paginator->getOffset();
        }




        \Tracy\Debugger::barDump($sql);
        \Tracy\Debugger::barDump($this->list["sql_params"]);


        if($this->dataSourceType == 'nette_database') {
            $rows = $this->database->queryArgs($sql, $this->list["sql_params"])->fetchAll();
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


    private function export($head, $data, $format = 'CSV') {

        //headers
        if (ob_get_level()) ob_end_clean();

        $nazev = 'export_'.date('Y-m-d Hi').".csv";

        header('Pragma: public');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Content-Description: File Transfer');
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename='.$nazev.';');
        header('Content-Transfer-Encoding: binary');

        //open file pointer to standard output
        $fp = fopen('php://output', 'w+');

//add BOM to fix UTF-8 in Excel
        fputs($fp, $bom =( chr(0xEF) . chr(0xBB) . chr(0xBF) ));
        if ($fp)
        {
            // hlavicka
            fputcsv($fp, $head, ";");

            foreach($data as $key => $val) {

                $pole = [];
                foreach($val as $v) {
                    $pole[] = trim(strip_tags((string)$v));
                }

                fputcsv($fp, $pole, ";");
            }

        }

        fclose($fp);

        $streamSize = ob_get_length();

        header('Content-Length: '.$streamSize);

        die(""); // musi tu byt, aby se nevykreslila stranka

    }


    public function setRowClass($callback) {

        $this->rowClass = $callback;

    }

    public static function vyvolatChybu($chyba) {
        throw new \Exception($chyba);
    }


}