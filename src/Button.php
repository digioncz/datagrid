<?php
namespace Digioncz\Datagrid;
class Button
{

    public $name;
    public $link;
    public $css_class;
    public $params;    
    public $width = false;     

    public function __construct($database, $name, $link, $css_class = '', $params = []) {

        $this->name = $name;
        $this->link = $link;
        $this->css_class = $css_class;
        $this->params = $params;

        dump($this);

    }


    public function setWidth($width) {
        if($width != false) {
            $width = (int)$width; // prevest na cislo
        }

        $this->width = $width;
        return $this;
    }


}