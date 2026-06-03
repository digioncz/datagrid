<?php
namespace Digioncz\Datagrid;
class Button
{

    public string $name;
    public string $link;
    public string $css_class = '';
    public array $params = [];
    public int|false $width = false;

    public function __construct($name, $link, $css_class = '', $params = []) {

        $this->name = $name;
        $this->link = $link;
        $this->css_class = $css_class;
        $this->params = $params;

    }


    public function setWidth($width): self {
        if($width != false) {
            $width = (int)$width; // prevest na cislo
        }

        $this->width = $width;
        return $this;
    }


}