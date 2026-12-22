import { useState } from "react";
import {
  api,
  errorText,
  label,
  money,
  type StockTransfer,
  type TransferLine,
} from "../api";
import { useApp } from "../hooks";
import { Button, ErrorBox, Modal, Time } from "./shared";

/** Cost, brand and serials of one transferred item. */
export function TransferBatches({ line }: { line: TransferLine }) {
  return (
    <ul className="transfer-batches">
      {line.batches.map((batch, index) => (
        <li key={index}>
          {batch.quantity} {line.unit}(s) at {money(batch.unit_cost)} each
          {batch.brand && ` · ${batch.brand}`}
          {batch.supplier && ` · ${batch.supplier}`}
          {batch.serials.length > 0 && (
            <small className="return-serials">{batch.serials.join("\n")}</small>
          )}
        </li>
      ))}
    </ul>
  );
}

export function TransferDetails({
  transfer,
  close,
  done,
}: {
  transfer: StockTransfer;
  close: () => void;
  done: () => void;
}) {
  const { notify } = useApp();
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const out = transfer.direction === "out";
  async function cancel() {
    setBusy(true);
    setError("");
    try {
      await api.post(`/transfers/${transfer.id}/cancel`);
      notify("Transfer cancelled. The stock is back in this branch.");
      done();
      close();
    } catch (caught) {
      setError(errorText(caught));
      setBusy(false);
      done();
    }
  }
  return (
    <Modal
      title={transfer.reference}
      subtitle={`${out ? "Sent to" : "Sent from"} ${transfer.branch_name} · ${label(transfer.status)}`}
      close={() => {
        if (!busy) close();
      }}
    >
      <div className="transfer-body">
        <ErrorBox message={error} />
        <p className="muted">
          Sent by {transfer.sent_by} on <Time value={transfer.sent_at} />
          {transfer.closed_at && (
            <>
              {" · "}
              {label(transfer.status)} by {transfer.closed_by} on{" "}
              <Time value={transfer.closed_at} />
            </>
          )}
        </p>
        {transfer.note && <p className="muted">Note: {transfer.note}</p>}
        {transfer.close_reason && (
          <p className="muted">Reason: {transfer.close_reason}</p>
        )}
        {transfer.status === "receiving" && (
          <p className="notice">
            {transfer.branch_name} has started receiving this transfer, so it
            can no longer be cancelled here. They can finish or reject it.
          </p>
        )}
        {transfer.lines.map((line) => (
          <div className="transfer-line" key={line.position}>
            <strong>
              {line.quantity} × {line.name}
            </strong>
            <small>{line.sku}</small>
            <TransferBatches line={line} />
          </div>
        ))}
        {confirming && (
          <p className="notice" role="status">
            Cancel this transfer and put the stock back in this branch? Only do
            this if the items have not left.
          </p>
        )}
      </div>
      <div className="modal-footer">
        {out && transfer.status === "in_transit" && (
          <Button
            variant="danger"
            disabled={busy}
            onClick={() => (confirming ? void cancel() : setConfirming(true))}
          >
            {busy
              ? "Cancelling…"
              : confirming
                ? "Yes, cancel transfer"
                : "Cancel transfer"}
          </Button>
        )}
        <Button variant="secondary" disabled={busy} onClick={close}>
          Close
        </Button>
      </div>
    </Modal>
  );
}
