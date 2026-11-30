<?php

namespace App\Src;

class TelegramMessage
{
    private $name;
    private $telephone;
    private $place;
    private $token = "5627833494:AAHttwlibnbYQIhq37aYuTiPUgT5AJNGzTs";
    private $chat_id = "-705938065";

    public function __construct($name, $telephone = null, $place = null)
    {
        $this->name = $name;
        $this->telephone = $telephone;
        $this->place = $place;
    }

    private function getMessage() {
        $template = null;
        $txt = null;
        $message = null;

        if($this->telephone) {
            $template = array(
                "Имя:" => $this->name,
                "Телефон:" => $this->telephone,
                "Цель:" => $this->place,
            );
        }

        if($template) {
            foreach($template as $key => $value) {
                $txt .= "<b>".$key."</b> ".$value."%0A";
            };

            $message = '<b>Заявка с сайта:</b>'."%0A" . $txt;
        }

        return $message;
    }

    public function sendMessage() {

        return fopen("https://api.telegram.org/bot{$this->token}/sendMessage?chat_id={$this->chat_id}&parse_mode=html&text={$this->getMessage()}","r");
    }
}
