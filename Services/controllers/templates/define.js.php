<?php

// Variante PQR de src/legacy/controllers/generator/webservice/templates/define.js.php SIN
// /api/public/generateWsToken: el formulario público consume la zona /api/ws/pqr, que no usa
// token de funcionario (docs/planes/acceso-publico-api.md, F2).

$code = <<<JAVASCRIPT
    $(function () {
        window.baseUrl = '$baseUrl';

        window.notification = function (options) {
            function convertTypeToColor(type) {
                let data = {
                    success: "green",
                    error: "red",
                    info: "blue",
                    warning: "yellow"
                };

                return data[type];
            }

            const iziDefaultOptions = {
                position: "topRight",
                timeout: 30000,
            };

            if (options.type) {
                options.color = convertTypeToColor(options.type);
            }

            options = $.extend({}, iziDefaultOptions, options);
            iziToast.show(options);
        }

        window.toggleButton = function (selector='form_buttons') {
            $("#" + selector).find('button,[id^="spiner"]').toggleClass('d-none');
        }

        window.getFormObject = function (serializeArray) {
            let jsonObj = {};
            $.map(serializeArray, function (n) {
                jsonObj[n.name] = n.value;
            });
            return jsonObj;
        }

        window.getVariableFromUrl = (
            param,
            url = window.location.href,
            method = 'get') => {
            return (new URL(url)).searchParams[method](param);
        };

        window.getUrlParam = (
            param,
            url = window.location.href,
            method = 'get') => {
            return (new URL(url)).searchParams[method](param);
        };

        $.ajaxSetup({
            method: 'GET',
            dataType: 'json',
            beforeSend(jqXHR, settings) {
                if (!settings.url.startsWith("/")) {
                    settings.url = window.baseUrl + settings.url;
                }
            },
            error(jqXHR, textStatus, errorThrown) {
                console.error(jqXHR, textStatus, errorThrown);
                if (+jqXHR.status === 404 || +jqXHR.status === 500) {
                    window.notification({
                        color: 'red',
                        title: 'Error interno!',
                        message: 'No es posible procesar la solicitud'
                    });
                }
            }
        });
    });
    JAVASCRIPT;

echo $code;
