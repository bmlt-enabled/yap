@include('admin.partials.nav')
<link rel="stylesheet" href="<?php echo url("/public/dist/css/yap-reports.min.css")?>">
<div class="container">
    <div class="alert alert-success" role="alert" style="display:none;" id="voicemail-deleted-alert">
        Saved.
    </div>
    <h3 class="voicemail-title"><?php
                                $serviceBodyId = request()->query('service_body_id');
                                $service_body = $rootServer->getServiceBody($serviceBodyId);
                                echo e(sprintf("%s for %s", $settings->word('voicemail'), $service_body->name ?? $serviceBodyId)) ;?>
    </h3>
    <p class="text-muted">Delete permanently removes the recording from Twilio. This cannot be undone.</p>
    @if (is_numeric(request()->query('restored')))
        <?php $restoredCount = intval(request()->query('restored')); ?>
        <div class="alert alert-success" role="alert" id="voicemail-restored-alert">
            Restored {{ $restoredCount }} hidden {{ $restoredCount === 1 ? 'voicemail' : 'voicemails' }}. Delete them to remove the recordings from Twilio.
        </div>
    @endif
    @if (($hiddenVoicemailCount ?? 0) > 0)
        <div class="alert alert-info d-flex justify-content-between align-items-center" role="alert" id="voicemail-hidden-alert">
            <span>
                @if ($hiddenVoicemailCount === 1)
                    1 voicemail was only hidden by an earlier version of Yap. Its recording may still be in Twilio.
                @else
                    {{ $hiddenVoicemailCount }} voicemails were only hidden by an earlier version of Yap. Their recordings may still be in Twilio.
                @endif
                Restore them to this list, then delete them to remove the recordings.
            </span>
            <button type="button" class="btn btn-sm btn-info ml-2" id="restore-hidden-voicemails" onclick="restoreHiddenVoicemails({{ intval($serviceBodyId) }}, {{ $hiddenVoicemailCount }})">Restore hidden voicemails</button>
        </div>
    @endif
    <button type="button" class="btn btn-danger mb-2" onclick="deleteSelectedVoicemails()">Delete selected</button>
    <div id="voicemail-table"></div>
@include('admin.partials.footer')
    <script src="<?php echo url("/public/dist/js/yap-reports.min.js")?>"></script>
    <script type="text/javascript">
        var darkTheme = "<?php echo url("/public/dist/css/yap-tabulator-dark.min.css")?>";
        var lightTheme = "<?php echo url("/public/dist/css/yap-tabulator-dark.min.css")?>";
        loadTabulatorTheme();
        <?php
        $voicemailRows = $voicemail->get($serviceBodyId);
        foreach ($voicemailRows as $voicemailRow) {
            $voicemailRow->recording_url = null;
            if (!empty($voicemailRow->meta)) {
                $voicemailMeta = json_decode($voicemailRow->meta);
                if (isset($voicemailMeta->url)) {
                    $voicemailRow->recording_url =
                        \App\Http\Controllers\MediaController::proxyUrl($voicemailMeta->url);
                }
            }
        }
        ?>
        var data = <?php echo json_encode($voicemailRows)?>;
        var table = new Tabulator("#voicemail-table", {
            data: data,
            layout:"fitColumns",
            responsiveLayout:"hide",
            tooltips:true,
            addRowPos:"top",
            history: true,
            pagination:"local",
            paginationSize:20,
            movableColumns:true,
            resizableRows:true,
            selectable:true,
            initialSort:[
                {column:"event_time", dir:"desc"},
            ],
            columns:[
                {formatter:"rowSelection", titleFormatter:"rowSelection", hozAlign:"center", headerSort:false, width:40, cellClick:function(e, cell){
                    cell.getRow().toggleSelect();
                }},
                {title:"Timestamp", field:"event_time", mutator: toCurrentTimezone},
                {title:"CallSid", field:"callsid"},
                {title:"From", field:"from_number"},
                {title:"To", field:"to_number"},
                {title:"Pin", field:"pin"},
                {formatter:function(cell, formatterParams) {
                        var actionString = "";
                        var row = cell.getRow();
                        var callsid = row.getData().callsid
                        var recordingUrl = row.getData().recording_url
                        if (recordingUrl != null) {
                            actionString = "<button class=\"btn btn-sm btn-primary\" onclick=\"location.href='" + recordingUrl + "'\">Play</button> "
                        }
                        if (callsid) {
                            actionString += "<button class=\"btn btn-sm btn-danger\" title=\"Permanently delete this recording from Twilio\" onclick=\"deleteVoicemail('" + callsid + "')\">Delete</button>";
                        }
                        return actionString;
                    }, cellClick:function(e) {
                        e.stopPropagation();
                    }},
            ],
            rowFormatter:function(row) {
                //create and style holder elements
                var holderEl = document.createElement("div");
                var tableEl = document.createElement("div");
                tableEl.style.border = "1px solid #333";
            }
        });
    </script>
