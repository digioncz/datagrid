<?php
namespace Digioncz\Datagrid;
class Column
{

    public $type;
    public $col;
    public $name;
    public $format;
    public $width = false;

    public $filter = true;
    public $filter_type = "input";
    public $filter_mode = "like";

    public $sort = true;
    public $escaping = true;


    public $renderer = false;

    /** @var \Nette\Database\Context */
    public $database;

    public function __construct(\Nette\Database\Context $database, $type, $col, $name, $format) {

        if(!in_array($type, ["text", "date", "datetime", "float"])) {
            $lf = new ListFactory($database);
            $lf::vyvolatChybu("Typ ".$type." neexistuje");
        }

        // pokud je typ, ktery ma specialni druh filtrovani
        if(in_array($type, ["date", "datetime"])) {

            $this->filter_type = $type."_range";
            $this->filter_mode = 'special_date'; // todo to dodelat

        }


        $this->database = $database;

        $this->type = $type;
        $this->col = $col;
        $this->name = $name;
        $this->format = $format;

    }

    // pomocna funkce na vypis dat pomoci vlastniho vystupu
    public function renderer($row) {
        $fnc = $this->renderer;
        return $fnc($row);
    }



    public function setRenderer($callback) {
        $this->renderer = $callback;
        return $this;
    }

    public function setWidth($width) {
        if($width != false) {
            $width = (int)$width; // prevest na cislo
        }

        $this->width = $width;
        return $this;
    }

    public function enableEscaping() {
        $this->escaping = true;
        return $this;
    }

    public function disableEscaping() {
        $this->escaping = false;
        return $this;
    }

    public function enableFilter() {
        $this->filter = true;
        return $this;
    }

    public function enableSort() {
        $this->sort = true;
        return $this;
    }

    public function disableFilter() {
        $this->filter = false;
        return $this;
    }

    public function disableSort() {
        $this->sort = false;
        return $this;
    }

    public function setFilterType($type) {
        $this->filter_type = $type;
        return $this;
    }

    public function setFilterData($data) {
        $this->filter_data = $data;

        // zmenime typ, aby nebylo nutne to volat samostatne
        $this->filter_type = "select";

        return $this;
    }

}