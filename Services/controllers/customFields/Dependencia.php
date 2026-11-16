<?php

namespace App\Bundles\pqr\Services\controllers\customFields;

class Dependencia extends Autocomplete
{
    public function getAdditionJsWs(): string
    {
        return <<<JAVASCRIPT
            let options_{$this->CamposFormato->nombre} = {
              placeholder: "Ingrese el nombre",
              multiple: false,
              ajax: {
                delay: 400,
                url: `/api/ws/pqr/fields/{$this->CamposFormato->nombre}/options`,
                dataType: "json",
                data: function(p) {
                  return { term: p.term };
                }
              }
            };
            $('#{$this->CamposFormato->nombre}').select2(options_{$this->CamposFormato->nombre});
            JAVASCRIPT;
    }
}
