jQuery(function ($) {
    var $teamId   = $('input[name="team_id"]');
    var $teamName = $('input[name="team_name"]');

    if (!$teamId.length || !$teamName.length) {
        return;
    }

    function getQueryParam(name) {
        var results = new RegExp('[\\?&]' + name + '=([^&#]*)').exec(window.location.search);
        return results ? decodeURIComponent(results[1].replace(/\+/g, ' ')) : '';
    }

    // If URL has ?team_id= and the field is empty, pre-fill it and trigger our lookup
    var urlTeamId = getQueryParam('team_id');
    if (urlTeamId && !$teamId.val()) {
        $teamId.val(urlTeamId);
    }

    var lastRequested = null;

    function lookupTeamName() {
        var val = $.trim($teamId.val());
        if (!val) {
            return;
        }
        lastRequested = val;

        $.post(NTLTeamReg.ajax_url, {
            action: 'ntl_lookup_team',
            nonce: NTLTeamReg.nonce,
            team_id: val
        }).done(function (resp) {
            if (!resp || !resp.success) {
                return;
            }
            if (lastRequested !== val) {
                return;
            }
            if (resp.data && resp.data.team_name) {
                if (!$teamName.val()) {
                    $teamName.val(resp.data.team_name);
                }
            }
        });
    }

    // If we pre-filled from URL, do lookup immediately
    if (urlTeamId) {
        lookupTeamName();
    }

    // Trigger on blur/change of Team ID field
    $teamId.on('blur change', lookupTeamName);
});
