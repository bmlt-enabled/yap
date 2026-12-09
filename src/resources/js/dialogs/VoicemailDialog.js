import React, { useEffect, useState } from 'react';
import {
    Button,
    Checkbox,
    Dialog,
    DialogActions,
    DialogContent,
    DialogTitle,
    Table,
    TableBody,
    TableCell,
    TableContainer,
    TableHead,
    TableRow,
    Paper,
    Alert,
    IconButton,
    Tooltip,
    Typography
} from '@mui/material';
import PlayArrowIcon from '@mui/icons-material/PlayArrow';
import DeleteIcon from '@mui/icons-material/Delete';
import apiClient from '../services/api';

// Each voicemail is one Twilio API call on the server, so a large selection
// sent as one request runs past the request timeout (#1708). Delete selected
// sends it in batches of this size, one after another.
const DELETE_BATCH_SIZE = 25;

// A proxy's gateway timeout (504, or Cloudflare's 524) or no response at all
// doesn't mean the request failed on the server: it may still have finished.
function mayHaveFinished(error) {
    const status = error.response?.status;
    return !error.response || status === 504 || status === 524;
}

export function VoicemailDialog({ open, onClose, serviceBodyId, serviceBodyName }) {
    const [voicemails, setVoicemails] = useState([]);
    const [selected, setSelected] = useState([]);
    const [hiddenCount, setHiddenCount] = useState(0);
    const [restoring, setRestoring] = useState(false);
    const [deleteProgress, setDeleteProgress] = useState(null);
    const [loading, setLoading] = useState(true);
    const [alert, setAlert] = useState({ show: false, message: '', severity: 'success' });

    const fetchVoicemails = async () => {
        try {
            const response = await apiClient.get(`/api/v1/voicemail?serviceBodyId=${serviceBodyId}`);
            setVoicemails(response.data.data);
            setHiddenCount(response.data.hidden_count || 0);
            setSelected([]);
        } catch (error) {
            console.error('Error fetching voicemails:', error);
            setAlert({
                show: true,
                message: 'Error loading voicemails',
                severity: 'error'
            });
        } finally {
            setLoading(false);
        }
    };

    const handleDelete = async (callsid) => {
        if (!callsid) {
            return;
        }
        if (!window.confirm('Permanently delete this voicemail recording from Twilio? This cannot be undone.')) {
            return;
        }
        try {
            await apiClient.delete(`/api/v1/voicemail/${callsid}?serviceBodyId=${serviceBodyId}`);
            setAlert({
                show: true,
                message: 'Voicemail recording permanently deleted from Twilio',
                severity: 'success'
            });
            fetchVoicemails();
        } catch (error) {
            console.error('Error deleting voicemail:', error);
            setAlert({
                show: true,
                message: error.response?.data?.message || 'Error deleting voicemail',
                severity: 'error'
            });
        }
    };

    const handleDeleteSelected = async () => {
        if (selected.length === 0) {
            return;
        }
        const noun = selected.length === 1 ? 'recording' : 'recordings';
        if (!window.confirm(`Permanently delete ${selected.length} voicemail ${noun} from Twilio? This cannot be undone.`)) {
            return;
        }
        const callsids = selected.slice();
        const total = callsids.length;
        const deleted = [];
        const failed = [];
        let errorMessage = null;
        setDeleteProgress({ done: 0, total });
        for (let offset = 0; offset < total; offset += DELETE_BATCH_SIZE) {
            const batch = callsids.slice(offset, offset + DELETE_BATCH_SIZE);
            try {
                const response = await apiClient.post(`/api/v1/voicemail/delete?serviceBodyId=${serviceBodyId}`, {
                    callsids: batch
                });
                if (!response.data || typeof response.data !== 'object') {
                    throw new Error('No JSON in the delete response');
                }
                deleted.push(...(response.data.deleted || []));
                failed.push(...(response.data.failed || []));
                setDeleteProgress({ done: Math.min(offset + batch.length, total), total });
            } catch (error) {
                console.error('Error deleting voicemails:', error);
                errorMessage = error.response?.data?.message || 'Error deleting voicemails';
                break;
            }
        }
        setDeleteProgress(null);

        if (errorMessage) {
            const done = deleted.length > 0 ? `Deleted ${deleted.length} voicemail(s) before the error. ` : '';
            setAlert({ show: true, message: done + errorMessage, severity: 'error' });
        } else if (failed.length === 0) {
            setAlert({
                show: true,
                message: 'Voicemail recordings permanently deleted from Twilio',
                severity: 'success'
            });
        } else {
            setAlert({
                show: true,
                message: `Deleted ${deleted.length} voicemail(s). ${failed.length} could not be deleted.`,
                severity: 'error'
            });
        }
        // Reload once at the end: a batch that errored may still have
        // deleted some voicemails on the server.
        fetchVoicemails();
    };

    const handleRestoreHidden = async () => {
        const noun = hiddenCount === 1 ? 'voicemail' : 'voicemails';
        if (!window.confirm(`Restore ${hiddenCount} hidden ${noun} to this list? You can then delete them to remove the recordings from Twilio.`)) {
            return;
        }
        setRestoring(true);
        try {
            const response = await apiClient.post(`/api/v1/voicemail/restore?serviceBodyId=${serviceBodyId}`);
            if (!response.data || typeof response.data !== 'object') {
                // A reply without JSON doesn't mean the restore failed.
                setAlert({
                    show: true,
                    message: 'The restore did not report back. The list below has been reloaded to show what was restored.',
                    severity: 'warning'
                });
                fetchVoicemails();
                return;
            }
            const restored = response.data.restored || 0;
            setHiddenCount(0);
            setAlert({
                show: true,
                message: `Restored ${restored} hidden ${restored === 1 ? 'voicemail' : 'voicemails'}. Delete them to remove the recordings from Twilio.`,
                severity: 'success'
            });
            fetchVoicemails();
        } catch (error) {
            console.error('Error restoring hidden voicemails:', error);
            if (mayHaveFinished(error)) {
                // The server may still have finished the restore (#1708):
                // reload the list and hidden count instead of only an error.
                setAlert({
                    show: true,
                    message: 'The restore took too long to answer. The list below has been reloaded to show what was restored; if voicemails are still hidden, try again.',
                    severity: 'warning'
                });
                fetchVoicemails();
                return;
            }
            setAlert({
                show: true,
                message: error.response?.data?.message || 'Error restoring hidden voicemails',
                severity: 'error'
            });
        } finally {
            setRestoring(false);
        }
    };

    const handlePlay = (recordingUrl) => {
        // recording_url is a signed /media proxy link: Twilio requires Basic
        // Auth on recordings, so the server fetches the audio on our behalf.
        window.open(recordingUrl, '_blank', 'noopener');
    };

    const toggleSelected = (callsid) => {
        setSelected((current) => (
            current.includes(callsid)
                ? current.filter((id) => id !== callsid)
                : current.concat(callsid)
        ));
    };

    const selectableCallsids = voicemails.map((voicemail) => voicemail.callsid).filter(Boolean);
    const allSelected = selectableCallsids.length > 0
        && selectableCallsids.every((callsid) => selected.includes(callsid));

    useEffect(() => {
        if (open) {
            fetchVoicemails();
        }
    }, [open, serviceBodyId]);

    return (
        <Dialog
            open={open}
            onClose={onClose}
            maxWidth="lg"
            fullWidth
        >
            <DialogTitle>
                Voicemail for {serviceBodyName}
            </DialogTitle>
            <DialogContent>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                    Delete permanently removes the recording from Twilio. This cannot be undone.
                </Typography>
                {alert.show && (
                    <Alert
                        severity={alert.severity}
                        onClose={() => setAlert({ ...alert, show: false })}
                        sx={{ mb: 2 }}
                    >
                        {alert.message}
                    </Alert>
                )}
                {hiddenCount > 0 && (
                    <Alert
                        severity="info"
                        sx={{ mb: 2 }}
                        action={(
                            <Button
                                color="inherit"
                                size="small"
                                disabled={restoring}
                                onClick={handleRestoreHidden}
                            >
                                Restore hidden voicemails
                            </Button>
                        )}
                    >
                        {hiddenCount === 1
                            ? '1 voicemail was only hidden by an earlier version of Yap. Its recording may still be in Twilio.'
                            : `${hiddenCount} voicemails were only hidden by an earlier version of Yap. Their recordings may still be in Twilio.`}
                        {' '}Restore them to this list, then delete them to remove the recordings.
                    </Alert>
                )}
                <Button
                    variant="contained"
                    color="error"
                    disabled={selected.length === 0 || deleteProgress !== null}
                    onClick={handleDeleteSelected}
                    sx={{ mb: 2 }}
                >
                    Delete selected
                </Button>
                {deleteProgress !== null && (
                    <Typography
                        component="span"
                        variant="body2"
                        color="text.secondary"
                        role="status"
                        sx={{ ml: 2 }}
                    >
                        {`Deleting ${deleteProgress.done} of ${deleteProgress.total}...`}
                    </Typography>
                )}
                <TableContainer component={Paper}>
                    <Table size="small">
                        <TableHead>
                            <TableRow>
                                <TableCell padding="checkbox">
                                    <Checkbox
                                        size="small"
                                        checked={allSelected}
                                        disabled={selectableCallsids.length === 0}
                                        onChange={() => setSelected(allSelected ? [] : selectableCallsids)}
                                        inputProps={{ 'aria-label': 'Select all voicemails' }}
                                    />
                                </TableCell>
                                <TableCell>Timestamp</TableCell>
                                <TableCell>CallSid</TableCell>
                                <TableCell>From</TableCell>
                                <TableCell>To</TableCell>
                                <TableCell>Pin</TableCell>
                                <TableCell>Actions</TableCell>
                            </TableRow>
                        </TableHead>
                        <TableBody>
                            {loading ? (
                                <TableRow>
                                    <TableCell colSpan={7} align="center">Loading...</TableCell>
                                </TableRow>
                            ) : voicemails.length === 0 ? (
                                <TableRow>
                                    <TableCell colSpan={7} align="center">No voicemails found</TableCell>
                                </TableRow>
                            ) : (
                                voicemails.map((voicemail) => (
                                    <TableRow key={voicemail.callsid || voicemail.event_time}>
                                        <TableCell padding="checkbox">
                                            <Checkbox
                                                size="small"
                                                checked={selected.includes(voicemail.callsid)}
                                                disabled={!voicemail.callsid}
                                                onChange={() => toggleSelected(voicemail.callsid)}
                                                inputProps={{ 'aria-label': `Select voicemail ${voicemail.callsid}` }}
                                            />
                                        </TableCell>
                                        <TableCell>{new Date(voicemail.event_time).toLocaleString()}</TableCell>
                                        <TableCell>{voicemail.callsid}</TableCell>
                                        <TableCell>{voicemail.from_number}</TableCell>
                                        <TableCell>{voicemail.to_number}</TableCell>
                                        <TableCell>{voicemail.pin}</TableCell>
                                        <TableCell>
                                            {voicemail.recording_url && (
                                                <Tooltip title="Play">
                                                    <IconButton
                                                        size="small"
                                                        color="primary"
                                                        onClick={() => handlePlay(voicemail.recording_url)}
                                                    >
                                                        <PlayArrowIcon />
                                                    </IconButton>
                                                </Tooltip>
                                            )}
                                            <Tooltip title="Permanently delete recording from Twilio">
                                                <span>
                                                    <IconButton
                                                        size="small"
                                                        color="error"
                                                        disabled={!voicemail.callsid}
                                                        onClick={() => handleDelete(voicemail.callsid)}
                                                    >
                                                        <DeleteIcon />
                                                    </IconButton>
                                                </span>
                                            </Tooltip>
                                        </TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </TableContainer>
            </DialogContent>
            <DialogActions>
                <Button onClick={onClose}>Close</Button>
            </DialogActions>
        </Dialog>
    );
}
