<?php
namespace Digioncz\Datagrid;
class Column
{
    const TYPE_TEXT = "text";
    const TYPE_DATE = "date";
    const TYPE_DATETIME = "datetime";
    const TYPE_FLOAT = "float";

    const ALLOWED_TYPES = [
        self::TYPE_TEXT,
        self::TYPE_DATE,
        self::TYPE_DATETIME,
        self::TYPE_FLOAT
    ];

    public string $type;
    public string $col;
    public string $name;
    public ?string $format = null;
    public int|false $width = false;

    public bool $filter = true;
    public string $filter_type = "input";
    public string $filter_mode = "like";
    public array $filter_data = [];

    public bool $sort = true;
    public bool $escaping = true;

    /** @var callable|false */
    public $renderer = false;

    public function __construct($type, $col, $name, $format) {

        if(!in_array($type, self::ALLOWED_TYPES)) {
            ListFactory::vyvolatChybu("Typ '".$type."' neexistuje. Povolené typy: " . implode(', ', self::ALLOWED_TYPES));
        }

        // pokud je typ, ktery ma specialni druh filtrovani
        if(in_array($type, [self::TYPE_DATE, self::TYPE_DATETIME])) {

            $this->filter_type = $type."_range";
            $this->filter_mode = 'special_date'; // todo to dodelat

        }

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



    public function setRenderer(callable $callback): self {
        $this->renderer = $callback;
        return $this;
    }

    public function setWidth($width): self {
        if($width != false) {
            $width = (int)$width; // prevest na cislo
        }

        $this->width = $width;
        return $this;
    }

    public function enableEscaping(): self {
        $this->escaping = true;
        return $this;
    }

    public function disableEscaping(): self {
        $this->escaping = false;
        return $this;
    }

    public function enableFilter(): self {
        $this->filter = true;
        return $this;
    }

    public function enableSort(): self {
        $this->sort = true;
        return $this;
    }

    public function disableFilter(): self {
        $this->filter = false;
        return $this;
    }

    public function disableSort(): self {
        $this->sort = false;
        return $this;
    }

    public function setFilterType($type): self {
        $this->filter_type = $type;
        return $this;
    }

    public function setFilterData($data): self {
        $this->filter_data = $data;

        // zmenime typ, aby nebylo nutne to volat samostatne
        $this->filter_type = "select";

        // select nabizi konkretni hodnoty z whitelistu -> presna shoda (= ?), ne LIKE '%hodnota%'
        $this->filter_mode = "same";

        return $this;
    }

    // umozni u selectu zmenit operator (napr. not_same) - operatorova nabidka se u selectu nezobrazuje
    public function setFilterMode($mode): self {
        $this->filter_mode = $mode;
        return $this;
    }

}