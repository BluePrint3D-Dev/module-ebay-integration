/**
 * Copyright (c) 2026 BluePrint3D Ltd. All rights reserved.
 *
 * Commercial Software License (EULA)
 * This software is licensed, not sold. Unauthorized reproduction, distribution,
 * reverse engineering, or sublicensing of this source code, modified or
 * unmodified, without an active license agreement from BluePrint3D Ltd
 * is strictly prohibited.
 *
 * @author    BluePrint3D Ltd <support@blueprint3d.dev>
 * @copyright 2026 BluePrint3D Ltd (Company No. 13473806)
 * @license   Commercial Proprietary EULA (See LICENSE.txt)
 */
define(['jquery'], function ($) {
    'use strict';

    return function (config, element) {
        var $root = $(element),
            $form = $root.find('[data-role="form"]'),
            $message = $root.find('[data-role="message"]'),
            $submit = $root.find('[data-role="submit"]');

        function show(text, isError)
        {
            $message.text(text).css('color', isError ? '#c00' : '#080').show();
        }

        function submit()
        {
            var data = {form_key: config.formKey};

            $root.find('[data-field]').each(function () {
                data[$(this).data('field')] = $(this).val();
            });

            $submit.prop('disabled', true);
            $message.hide();

            $.ajax({url: config.url, type: 'POST', dataType: 'json', data: data})
                .done(function (response) {
                    if (response && response.success) {
                        show(response.message, false);
                        window.location.reload();
                    } else {
                        show(response && response.message ? response.message : 'Could not create the location.', true);
                        $submit.prop('disabled', false);
                    }
                })
                .fail(function () {
                    show('The request failed. Reload the page and try again.', true);
                    $submit.prop('disabled', false);
                });
        }

        $root.find('[data-role="toggle"]').on('click', function () {
            $form.toggle();
        });

        $submit.on('click', submit);

        // This sits inside the big configuration form: Enter must not save the whole page.
        $root.on('keydown', 'input', function (event) {
            if (event.which === 13) {
                event.preventDefault();
                submit();
            }
        });
    };
});
