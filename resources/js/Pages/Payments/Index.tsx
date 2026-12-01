import Container from "@/Components/Container";
import Pagination from "@/Components/Pagination";
import PageHeader from "@/Components/ui/PageHeader";
import { formatCurrency, formatDate } from "@/helpers/formatters";
import useAlerts from "@/hooks/useAlerts";
import { useBranch } from "@/hooks/useBranch";
import { PageProps } from "@/types";
import { Link, router } from "@inertiajs/react";
import { SegmentedControl, Table } from "@radix-ui/themes";
import DateFilter from "../Notes/components/DateFilter";

type Method = "cash" | "card" | "transfer";
type CardType = "credito" | "debito";

interface PaymentRow {
    id: number;
    note_id: number;
    folio: string | null;
    customer: string | null;
    date: string;
    cash: number;
    card: number;
    card_type: CardType | null;
    transfer: number;
    description: string | null;
}

interface Totals {
    count: number;
    cash: number;
    card: number;
    transfer: number;
}

interface Props extends PageProps {
    pagination: any;
    totals: Totals;
    method: Method | null;
    card_type: CardType | null;
}

const METHOD_LABEL: Record<Method, string> = { cash: "Efectivo", card: "Tarjeta", transfer: "Transferencia" };

const Tile = ({ label, value, active }: { label: string; value: number; active?: boolean }) => (
    <div className={`p-3 border rounded-card ${active ? "bg-sky-tint border-transparent" : "bg-white border-ash"}`}>
        <div className="text-xs font-medium text-steel">{label}</div>
        <div className="mt-1 text-xl font-semibold tabular-nums text-charcoal">{formatCurrency(value)}</div>
    </div>
);

/**
 * Pagos: cada abono o cobro por separado (no agrupado por nota), filtrable por método, para
 * cuadrar rápido contra el estado de cuenta del banco. Una nota que se cobró en dos partes
 * (mitad tarjeta, mitad transferencia) aparece aquí como dos filas, cada una con su método.
 */
const PaymentsIndex = ({ pagination, flash, totals, method, card_type: cardType }: Props) => {
    useAlerts(flash);
    const { currentBranchName } = useBranch();
    const payments: PaymentRow[] = pagination.data;

    const go = (changes: Record<string, string | number | null>) => {
        const params: Record<string, any> = { ...route().params, ...changes };
        delete params.page;
        Object.keys(params).forEach((k) => (params[k] === null || params[k] === "" ? delete params[k] : null));
        router.get(route("payments.index"), params, { preserveScroll: true });
    };

    return (
        <Container headTitle="Pagos">
            <PageHeader
                eyebrow={currentBranchName}
                title="Pagos"
                description={`${totals.count} ${totals.count === 1 ? "pago" : "pagos"} en el periodo`}
            />

            <div className="flex flex-wrap items-center gap-2 mb-4">
                <DateFilter routeName="payments.index" storageKey="date-filter-payments" />
                <SegmentedControl.Root value={method ?? "all"} onValueChange={(v) => go({ method: v === "all" ? null : v, card_type: null })}>
                    <SegmentedControl.Item value="all">Todos</SegmentedControl.Item>
                    <SegmentedControl.Item value="cash">Efectivo</SegmentedControl.Item>
                    <SegmentedControl.Item value="card">Tarjeta</SegmentedControl.Item>
                    <SegmentedControl.Item value="transfer">Transferencia</SegmentedControl.Item>
                </SegmentedControl.Root>
                {method === "card" && (
                    <SegmentedControl.Root value={cardType ?? "all"} onValueChange={(v) => go({ card_type: v === "all" ? null : v })}>
                        <SegmentedControl.Item value="all">Crédito y débito</SegmentedControl.Item>
                        <SegmentedControl.Item value="credito">Crédito</SegmentedControl.Item>
                        <SegmentedControl.Item value="debito">Débito</SegmentedControl.Item>
                    </SegmentedControl.Root>
                )}
            </div>

            {/* Totales del periodo filtrado (todas las páginas) */}
            <div className="grid grid-cols-3 gap-3 mb-4">
                <Tile label="Efectivo" value={totals.cash} active={method === "cash"} />
                <Tile label="Tarjeta" value={totals.card} active={method === "card"} />
                <Tile label="Transferencia" value={totals.transfer} active={method === "transfer"} />
            </div>

            {/* Escritorio: tabla */}
            <div className="hidden overflow-x-auto border md:block border-ash rounded-card">
                <Table.Root>
                    <Table.Header>
                        <Table.Row>
                            <Table.ColumnHeaderCell>Fecha</Table.ColumnHeaderCell>
                            <Table.ColumnHeaderCell>Nota</Table.ColumnHeaderCell>
                            <Table.ColumnHeaderCell>Cliente</Table.ColumnHeaderCell>
                            <Table.ColumnHeaderCell justify="end">Efectivo</Table.ColumnHeaderCell>
                            <Table.ColumnHeaderCell justify="end">Tarjeta</Table.ColumnHeaderCell>
                            <Table.ColumnHeaderCell justify="end">Transferencia</Table.ColumnHeaderCell>
                        </Table.Row>
                    </Table.Header>
                    <Table.Body>
                        {payments.map((p) => (
                            <Table.Row key={p.id} align="center" className="hover:bg-paper/60">
                                <Table.Cell className="whitespace-nowrap text-steel">{formatDate(p.date)}</Table.Cell>
                                <Table.Cell className="font-medium whitespace-nowrap text-charcoal">
                                    <Link href={route("notes.show", p.note_id)} className="hover:underline">
                                        {p.folio ?? `#${p.note_id}`}
                                    </Link>
                                </Table.Cell>
                                <Table.Cell className="text-steel">{p.customer || "—"}</Table.Cell>
                                <Table.Cell justify="end" className="tabular-nums text-charcoal">
                                    {p.cash > 0.009 ? formatCurrency(p.cash) : "—"}
                                </Table.Cell>
                                <Table.Cell justify="end" className="tabular-nums text-charcoal">
                                    {p.card > 0.009 ? (
                                        <>
                                            {formatCurrency(p.card)}
                                            {p.card_type && <div className="text-xs font-normal text-fog">{p.card_type === "credito" ? "Crédito" : "Débito"}</div>}
                                        </>
                                    ) : (
                                        "—"
                                    )}
                                </Table.Cell>
                                <Table.Cell justify="end" className="tabular-nums text-charcoal">
                                    {p.transfer > 0.009 ? formatCurrency(p.transfer) : "—"}
                                </Table.Cell>
                            </Table.Row>
                        ))}
                    </Table.Body>
                </Table.Root>
            </div>

            {/* Celular: tarjetas */}
            <ul className="space-y-2 md:hidden">
                {payments.map((p) => (
                    <li key={p.id} className="p-3 bg-white border border-ash rounded-card">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <Link href={route("notes.show", p.note_id)} className="font-medium text-charcoal hover:underline">
                                    {p.folio ?? `#${p.note_id}`}
                                </Link>
                                <div className="text-xs text-fog">{formatDate(p.date)}</div>
                                <div className="text-sm truncate text-steel">{p.customer || "—"}</div>
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-3 mt-2 text-sm">
                            {p.cash > 0.009 && (
                                <span>
                                    Efectivo <span className="font-medium tabular-nums">{formatCurrency(p.cash)}</span>
                                </span>
                            )}
                            {p.card > 0.009 && (
                                <span>
                                    Tarjeta{p.card_type ? ` (${p.card_type === "credito" ? "crédito" : "débito"})` : ""}{" "}
                                    <span className="font-medium tabular-nums">{formatCurrency(p.card)}</span>
                                </span>
                            )}
                            {p.transfer > 0.009 && (
                                <span>
                                    Transferencia <span className="font-medium tabular-nums">{formatCurrency(p.transfer)}</span>
                                </span>
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            {payments.length === 0 && (
                <div className="flex flex-col items-center justify-center py-16 text-center border border-ash rounded-card">
                    <p className="text-base font-medium text-charcoal">No hay pagos en este periodo</p>
                    <p className="mt-1 text-sm text-fog">Prueba con otro rango de fechas o quita el filtro de método.</p>
                </div>
            )}

            <Pagination pagination={pagination} />
        </Container>
    );
};

export default PaymentsIndex;
