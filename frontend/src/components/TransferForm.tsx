import { useRef, useState, type FormEvent } from "react";
import axios from "axios";
import { Camera, Minus, Plus, Send } from "lucide-react";
import { api, errorText, type Item } from "../api";
import { useApp, useLoad } from "../hooks";
import { BARCODE_MAX_LENGTH, validBarcode } from "../lib/barcode";
import { BarcodeScanner } from "./BarcodeScanner";
import { Button, ErrorBox, Field, Modal } from "./shared";

type Product = Pick<
  Item,
  "id" | "sku" | "name" | "stock" | "unit" | "serial_tracking"
>;
type Line = { key: string; itemId: string; quantity: string; serials: string };
const newLine = (values: Partial<Line> = {}): Line => ({
  key: crypto.randomUUID(),
  itemId: "",
  quantity: "1",
  serials: "",
  ...values,
});
const serialList = (text: string) =>
  text
    .split(/\r?\n/)
    .map((serial) => serial.trim())
    .filter(Boolean);

export function TransferForm({
  close,
  done,
}: {
  close: () => void;
  done: () => void;
}) {
  const { notify } = useApp();
  const products = useLoad<Product[]>("/items/options");
  const branches = useLoad<{ host: string; name: string }[]>(
    "/transfers/branches",
  );
  const [branch, setBranch] = useState("");
  const [note, setNote] = useState("");
  const [lines, setLines] = useState<Line[]>([newLine()]);
  const [code, setCode] = useState("");
  const [camera, setCamera] = useState(false);
  const [finding, setFinding] = useState(false);
  const [scanError, setScanError] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [uncertain, setUncertain] = useState(false);
  const scanInput = useRef<HTMLInputElement>(null);
  const key = useRef(crypto.randomUUID());
  const snapshot = useRef<object | null>(null);
  const destination =
    branch || (branches.data?.length === 1 ? branches.data[0].host : "");
  const product = (line: Line) =>
    products.data?.find((entry) => String(entry.id) === line.itemId);
  const quantity = (line: Line) =>
    product(line)?.serial_tracking
      ? serialList(line.serials).length
      : Number(line.quantity) || 0;

  const update = (rowKey: string, patch: Partial<Line>) =>
    setLines((current) =>
      current.map((line) =>
        line.key === rowKey ? { ...line, ...patch } : line,
      ),
    );

  async function scan(value: string) {
    if (finding || busy || uncertain) return;
    setScanError("");
    if (!validBarcode(value)) {
      setScanError("Scan or enter a valid item barcode or unit serial number.");
      return;
    }
    setFinding(true);
    try {
      const { data } = await api.get<{
        match: "unit" | "product";
        status: string;
        item: { id: number; name: string };
        unit: { serial_number: string } | null;
      }>("/items/lookup", { params: { barcode: value } });
      const found = products.data?.find((entry) => entry.id === data.item.id);
      if (!found) throw new Error(`${data.item.name} is not an active item.`);
      if (!data.unit && !found.serial_tracking && found.stock < 1)
        throw new Error(`${found.name} has no stock in this branch.`);
      if (found.serial_tracking && !data.unit)
        throw new Error("Scan the individual unit serial label for this item.");
      if (data.unit && !["In stock", "Returned to stock"].includes(data.status))
        throw new Error(`This unit cannot be sent. Status: ${data.status}.`);
      const existing = lines.find((line) => line.itemId === String(found.id));
      const serial = data.unit?.serial_number;
      if (existing) {
        const serials = serialList(existing.serials);
        if (serial && serials.includes(serial))
          throw new Error("This serial number has already been added.");
        update(
          existing.key,
          serial
            ? { serials: [...serials, serial].join("\n") }
            : { quantity: String((Number(existing.quantity) || 0) + 1) },
        );
      } else {
        const line = newLine({
          itemId: String(found.id),
          serials: serial || "",
        });
        setLines((current) => [
          ...current.filter((entry) => entry.itemId),
          line,
        ]);
      }
      setCode("");
    } catch (caught) {
      setScanError(errorText(caught));
    } finally {
      setFinding(false);
      setTimeout(() => scanInput.current?.focus(), 0);
    }
  }

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy || finding) return;
    const payload = snapshot.current || {
      request_key: key.current,
      branch: destination,
      note: note || null,
      items: lines.map((line) => ({
        item_id: Number(line.itemId),
        quantity: quantity(line),
        serials: product(line)?.serial_tracking ? line.serials : null,
      })),
    };
    snapshot.current = payload;
    setBusy(true);
    setError("");
    try {
      await api.post("/transfers", payload);
      notify("Stock sent. The other branch can now receive it.");
      done();
      close();
    } catch (caught) {
      setError(errorText(caught));
      if (
        axios.isAxiosError(caught) &&
        caught.response &&
        caught.response.status < 500
      ) {
        snapshot.current = null;
        key.current = crypto.randomUUID();
        setUncertain(false);
      } else setUncertain(true);
    } finally {
      setBusy(false);
    }
  }

  const total = lines.reduce((sum, line) => sum + quantity(line), 0);
  return (
    <>
      <Modal
        className="transfer-dialog"
        title="Send stock to another branch"
        subtitle="The stock leaves this branch now and stays in transit until they receive it."
        close={() => {
          if (!busy) close();
        }}
      >
        <form onSubmit={submit}>
          <fieldset className="transfer-body" disabled={busy || uncertain}>
            <ErrorBox message={error} />
            {uncertain && (
              <p className="notice">
                The result is uncertain. Retry with the same details, or check
                the transfer history before sending again.
              </p>
            )}
            <ErrorBox message={branches.error || products.error} />
            <Field label="Send to">
              <select
                required
                value={destination}
                onChange={(event) => setBranch(event.target.value)}
              >
                <option value="">Select branch</option>
                {branches.data?.map((entry) => (
                  <option key={entry.host} value={entry.host}>
                    {entry.name}
                  </option>
                ))}
              </select>
            </Field>
            <div className="return-item-scan">
              <Field label="Scan unit serial / item barcode">
                <input
                  ref={scanInput}
                  autoComplete="off"
                  autoCapitalize="off"
                  spellCheck={false}
                  maxLength={BARCODE_MAX_LENGTH}
                  placeholder="Scan a label to add it"
                  value={code}
                  onChange={(event) => setCode(event.target.value)}
                  onKeyDown={(event) => {
                    if (event.key === "Enter") {
                      event.preventDefault();
                      void scan(event.currentTarget.value);
                    }
                  }}
                />
              </Field>
              <div className="actions">
                <Button
                  type="button"
                  variant="secondary"
                  disabled={!products.data}
                  onClick={() => setCamera(true)}
                >
                  <Camera size={16} /> Use camera
                </Button>
                <Button
                  type="button"
                  variant="secondary"
                  disabled={!products.data || finding || !validBarcode(code)}
                  onClick={() => void scan(code)}
                >
                  {finding ? "Finding…" : "Add"}
                </Button>
              </div>
              <ErrorBox message={scanError} />
            </div>
            {lines.map((line, index) => {
              const selected = product(line);
              return (
                <div
                  className="transfer-line"
                  role="group"
                  aria-label={`Item ${index + 1}`}
                  key={line.key}
                >
                  <div className="receipt-line-heading">
                    <h4>Item {index + 1}</h4>
                    <Button
                      type="button"
                      variant="quiet"
                      aria-label={`Remove item ${index + 1}`}
                      disabled={lines.length === 1}
                      onClick={() =>
                        setLines((current) =>
                          current.filter((entry) => entry.key !== line.key),
                        )
                      }
                    >
                      <Minus size={17} />
                    </Button>
                  </div>
                  <div className="transfer-line-fields">
                    <Field label="Item">
                      <select
                        required
                        disabled={products.loading}
                        value={line.itemId}
                        onChange={(event) =>
                          update(line.key, {
                            itemId: event.target.value,
                            serials: "",
                          })
                        }
                      >
                        <option value="">
                          {products.loading ? "Loading items…" : "Select item"}
                        </option>
                        {products.data
                          ?.filter(
                            (entry) =>
                              String(entry.id) === line.itemId ||
                              (entry.stock > 0 &&
                                !lines.some(
                                  (row) => row.itemId === String(entry.id),
                                )),
                          )
                          .map((entry) => (
                            <option key={entry.id} value={entry.id}>
                              {entry.sku} · {entry.name} ({entry.stock} on hand)
                            </option>
                          ))}
                      </select>
                    </Field>
                    <Field label="Quantity">
                      <input
                        type="number"
                        required
                        min="1"
                        max={selected?.stock}
                        readOnly={!!selected?.serial_tracking}
                        value={
                          selected?.serial_tracking
                            ? quantity(line)
                            : line.quantity
                        }
                        onChange={(event) =>
                          update(line.key, { quantity: event.target.value })
                        }
                      />
                    </Field>
                  </div>
                  {selected?.serial_tracking && (
                    <Field label="Unit serial numbers">
                      <textarea
                        required
                        maxLength={130000}
                        autoCapitalize="off"
                        spellCheck={false}
                        placeholder="Scan above, or enter one serial per line"
                        value={line.serials}
                        onChange={(event) =>
                          update(line.key, { serials: event.target.value })
                        }
                      />
                    </Field>
                  )}
                </div>
              );
            })}
            <div>
              <Button
                type="button"
                variant="secondary"
                disabled={lines.length >= 100}
                onClick={() => setLines((current) => [...current, newLine()])}
              >
                <Plus size={16} /> Add item
              </Button>
            </div>
            <Field label="Note for the other branch">
              <input
                maxLength={500}
                placeholder="Optional"
                value={note}
                onChange={(event) => setNote(event.target.value)}
              />
            </Field>
          </fieldset>
          <div className="modal-footer">
            <span className="transfer-total">
              {total} unit{total === 1 ? "" : "s"}
            </span>
            <Button
              type="button"
              variant="secondary"
              disabled={busy}
              onClick={close}
            >
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={busy || finding || !products.data || !branches.data}
            >
              <Send size={16} />
              {busy
                ? "Sending…"
                : uncertain
                  ? "Retry same request"
                  : "Send stock"}
            </Button>
          </div>
        </form>
      </Modal>
      {camera && (
        <BarcodeScanner
          close={() => setCamera(false)}
          onConfirm={(value) => {
            setCamera(false);
            void scan(value);
          }}
        />
      )}
    </>
  );
}
