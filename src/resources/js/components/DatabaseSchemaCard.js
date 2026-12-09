import { useCallback, useEffect, useState } from "react";
import {
    Alert,
    Box,
    Button,
    Card,
    CardContent,
    Chip,
    CircularProgress,
    Dialog,
    DialogActions,
    DialogContent,
    DialogContentText,
    DialogTitle,
    LinearProgress,
    Stack,
    Table,
    TableBody,
    TableCell,
    TableContainer,
    TableHead,
    TableRow,
    Typography,
} from "@mui/material";
import {
    CheckCircle as CheckIcon,
    Storage as StorageIcon,
    Warning as WarningIcon,
} from "@mui/icons-material";
import apiClient from "../services/api";
import { useLocalization } from "../contexts/LocalizationContext";

/**
 * The one-time database upgrade for installs older than Laravel
 * (bmlt-enabled/yap#1709). Lists the tables whose engine, character set or
 * indexes differ from a fresh install, and upgrades them one request per
 * table so a large table doesn't hit a proxy timeout and the admin sees
 * progress. Top-level admins only: anyone else gets a 403 and sees nothing.
 */
export default function DatabaseSchemaCard({ refreshKey = 0 }) {
    const { getWord } = useLocalization();
    const [loading, setLoading] = useState(true);
    const [forbidden, setForbidden] = useState(false);
    const [loadFailed, setLoadFailed] = useState(false);
    const [status, setStatus] = useState(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [progress, setProgress] = useState(null);
    const [result, setResult] = useState(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const response = await apiClient.get('/api/v1/databaseSchema');
            setStatus(response.data);
            setLoadFailed(false);
        } catch (error) {
            if (error?.response?.status === 403) {
                setForbidden(true);
            } else {
                console.error('Error fetching database schema status:', error);
                setLoadFailed(true);
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load, refreshKey]);

    const runUpgrade = async () => {
        setConfirmOpen(false);
        setResult(null);
        const tables = (status?.tables || []).map((table) => table.table);
        const failed = [];
        let latest = status;

        for (let index = 0; index < tables.length; index++) {
            setProgress({ table: tables[index], index: index + 1, total: tables.length });
            try {
                const response = await apiClient.post(
                    '/api/v1/databaseSchema/upgrade',
                    { table: tables[index] },
                    { timeout: 0 },
                );
                failed.push(...(response.data.failed || []));
                latest = response.data;
            } catch (error) {
                const message = error?.response?.status === 409
                    ? getWord('database_schema_busy')
                    : (error?.response?.data?.error || error.message);
                failed.push({ table: tables[index], error: message });
                if (error?.response?.status === 409) {
                    break;
                }
            }
        }

        setProgress(null);
        setResult({ failed });
        if (latest) {
            setStatus(latest);
        }
        load();
    };

    if (forbidden || (status && status.supported === false)) {
        return null;
    }

    const tables = Array.isArray(status?.tables) ? status.tables : [];
    const pending = Boolean(status?.pending);

    return (
        <Card sx={{ mb: 3 }}>
            <CardContent>
                <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 2 }}>
                    {loading && !status ? (
                        <CircularProgress size={20} />
                    ) : pending ? (
                        <WarningIcon color="warning" />
                    ) : (
                        <CheckIcon color="success" />
                    )}
                    <Typography variant="h6" fontWeight="600">
                        {getWord('database_schema')}
                    </Typography>
                    {status && (
                        <Chip
                            size="small"
                            color={pending ? 'warning' : 'success'}
                            label={pending
                                ? (getWord('database_schema_tables_pending') || '').replace('%d', tables.length)
                                : getWord('database_schema_up_to_date_short')}
                        />
                    )}
                </Stack>

                {loadFailed && <Alert severity="error" sx={{ mb: 2 }}>{getWord('unable_to_check_status')}</Alert>}

                {result && result.failed.length === 0 && !pending && (
                    <Alert severity="success" sx={{ mb: 2 }}>{getWord('database_schema_done')}</Alert>
                )}
                {result && result.failed.length > 0 && (
                    <Alert severity="error" sx={{ mb: 2 }}>
                        {getWord('database_schema_failed')}
                        <Box component="ul" sx={{ m: 0, pl: 3 }}>
                            {result.failed.map((failure) => (
                                <li key={failure.table}>
                                    <Box component="span" fontFamily="monospace">{failure.table}</Box>: {failure.error}
                                </li>
                            ))}
                        </Box>
                    </Alert>
                )}

                {status && !pending && !result && (
                    <Alert severity="success">{getWord('database_schema_up_to_date')}</Alert>
                )}

                {pending && (
                    <>
                        <Typography variant="body2" sx={{ mb: 1 }}>
                            {getWord('database_schema_pending')}
                        </Typography>
                        <Alert severity="warning" sx={{ mb: 2 }}>
                            {getWord('database_schema_warning')}
                        </Alert>
                        <TableContainer sx={{ mb: 2 }}>
                            <Table size="small" aria-label={getWord('database_schema')}>
                                <TableHead>
                                    <TableRow>
                                        <TableCell>{getWord('database_schema_table')}</TableCell>
                                        <TableCell align="right">{getWord('database_schema_rows')}</TableCell>
                                        <TableCell>{getWord('database_schema_changes')}</TableCell>
                                    </TableRow>
                                </TableHead>
                                <TableBody>
                                    {tables.map((table) => (
                                        <TableRow key={table.table}>
                                            <TableCell>
                                                <Typography variant="body2" fontFamily="monospace">{table.table}</Typography>
                                            </TableCell>
                                            <TableCell align="right">{Number(table.rows).toLocaleString()}</TableCell>
                                            <TableCell>
                                                {table.changes.map((change) => (
                                                    <Typography key={change} variant="body2" color="text.secondary">
                                                        {change}
                                                    </Typography>
                                                ))}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </TableContainer>
                    </>
                )}

                {progress && (
                    <Box sx={{ mb: 2 }}>
                        <Typography variant="body2" sx={{ mb: 1 }}>
                            {(getWord('database_schema_upgrading') || '')
                                .replace('%s', progress.table)
                                .replace('%d', progress.index)
                                .replace('%d', progress.total)}
                        </Typography>
                        <LinearProgress
                            variant="determinate"
                            value={((progress.index - 1) / progress.total) * 100}
                        />
                    </Box>
                )}

                {pending && (
                    <Button
                        variant="contained"
                        color="warning"
                        startIcon={progress ? <CircularProgress size={16} color="inherit" /> : <StorageIcon />}
                        disabled={Boolean(progress) || loading}
                        onClick={() => setConfirmOpen(true)}
                    >
                        {getWord('database_schema_upgrade')}
                    </Button>
                )}
            </CardContent>

            <Dialog open={confirmOpen} onClose={() => setConfirmOpen(false)}>
                <DialogTitle>{getWord('database_schema_upgrade')}</DialogTitle>
                <DialogContent>
                    <DialogContentText>{getWord('database_schema_confirm')}</DialogContentText>
                </DialogContent>
                <DialogActions>
                    <Button onClick={() => setConfirmOpen(false)}>{getWord('cancel')}</Button>
                    <Button onClick={runUpgrade} color="warning" variant="contained" autoFocus>
                        {getWord('database_schema_upgrade')}
                    </Button>
                </DialogActions>
            </Dialog>
        </Card>
    );
}
