import { useState, type FormEvent } from "react";
import { Check } from "lucide-react";
import { api, errorText, type IncomingTransfer, type Item } from "../api";
import { useApp, useLoad } from "../hooks";
import { Button, ErrorBox, Field, Modal } from "./shared";
import { TransferBatches } from "./TransferDetails";

export function TransferReview({
  transfer,
  close,
  done,
}: {
  transfer: IncomingTransfer;
  close: () => void;
  done: () => void;
}) {
  const { notify } = useApp();
  const products =
    useLoad<Pick<Item, "id" | "sku" | "name">[]>("/items/options");
  const [items, setItems] = useState<Record<number, string>>(() =>
    Object.fromEntries(
      transfer.lines.map((line) => [
        line.position,
        line.match?.active ? String(line.match.id) : "",
      ]),
    ),
  );
  const [rejecting, setRejecting] = useState(false);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    const url = `/transfers/incoming/${transfer.uuid}`;
    try {
      if (rejecting)
        await api.post(`${url}/reject`, { branch: transfer.branch, reason });
      else
        await api.post(`${url}/receive`, {
          branch: transfer.branch,
          items: transfer.lines.map((line) => ({
            position: line.position,
            item_id: Number(items[line.position]),
          })),
        });
      notify(
        rejecting
          ? `Transfer rejected. The stock is back in ${transfer.branch_name}.`
          : "Transfer received. The stock is now in this branch.",
      );
      done();
      close();
    } catch (caught) {
      // Repeating either request is safe: the server settles each transfer once.
      setError(errorText(caught));
      setBusy(false);
    }
  }

  return (
    <Modal
      className="transfer-dialog"
      title={`Receive ${transfer.reference}`}
      subtitle={`From ${transfer.branch_name}, sent by ${transfer.sent_by || "unknown"}`}
      close={() => {
        if (!busy) close();
      }}
    >
      <form onSubmit={submit}>
        <fieldset className="transfer-body" disabled={busy}>
          <ErrorBox message={error} />
          {transfer.note && <p className="notice">{transfer.note}</p>}
          <p className="muted">
            Check the items and serial numbers against what arrived. Receive the
            whole transfer, or reject it to return all of it to{" "}
            {transfer.branch_name}.
          </p>
          <ErrorBox message={products.error} />
          {transfer.lines.map((line) => {
            const chosen = products.data?.find(
              (product) => String(product.id) === items[line.position],
            );
            return (
              <div className="transfer-line" key={line.position}>
                <strong>
                  {line.quantity} × {line.name}
                </strong>
                <small>{line.sku}</small>
                <TransferBatches line={line} />
                {!rejecting && (
                  <Field label="Add to this branch’s item">
                    <select
                      required
                      disabled={products.loading}
                      value={items[line.position]}
                      onChange={(event) =>
                        setItems((current) => ({
                          ...current,
                          [line.position]: event.target.value,
                        }))
                      }
                    >
                      <option value="">
                        {products.loading ? "Loading items…" : "Select item"}
                      </option>
                      {products.data?.map((product) => (
                        <option key={product.id} value={product.id}>
                          {product.sku} · {product.name}
                        </option>
                      ))}
                    </select>
                    {!line.match && (
                      <small>
                        This SKU is not in this branch’s catalogue. Select the
                        matching item, or add it in Item catalogue first.
                      </small>
                    )}
                    {line.match && !line.match.active && (
                      <small>
                        {line.match.sku} is inactive in this branch. Activate it
                        first, or select another item.
                      </small>
                    )}
                    {chosen && chosen.name !== line.name && (
                      <small className="transfer-warning">
                        The names differ. Make sure this is the same item.
                      </small>
                    )}
                  </Field>
                )}
              </div>
            );
          })}
          {rejecting && (
            <Field label="Reason for rejecting">
              <textarea
                required
                autoFocus
                minLength={3}
                maxLength={500}
                value={reason}
                onChange={(event) => setReason(event.target.value)}
              />
            </Field>
          )}
        </fieldset>
        <div className="modal-footer">
          <Button
            type="button"
            variant="secondary"
            disabled={busy}
            onClick={() => setRejecting(!rejecting)}
          >
            {rejecting ? "Back to receiving" : "Reject…"}
          </Button>
          <Button
            type="submit"
            variant={rejecting ? "danger" : ""}
            disabled={busy || (!rejecting && !products.data)}
          >
            <Check size={16} />
            {busy ? "Saving…" : rejecting ? "Reject transfer" : "Receive stock"}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
