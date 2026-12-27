import { useState } from "react";
import { api, errorText, type BranchStock } from "../api";
import { useApp } from "../hooks";
import { Button, ErrorBox } from "./shared";

function describe(branch: BranchStock, itemId: number) {
  const entry = branch.items[String(itemId)];
  if (!branch.reachable) return { entry, text: "Could not reach this branch" };
  if (!entry) return { entry, text: "Not in this branch’s catalogue" };
  return { entry, text: `${entry.available_stock} available` };
}

/** One line per branch, for a catalogue row. */
export function BranchStockSummary({
  branches,
  itemId,
}: {
  branches: BranchStock[];
  itemId: number;
}) {
  return branches.map((branch) => {
    const entry = branch.items[String(itemId)];
    return (
      <small key={branch.name} className="branch-stock-line">
        {branch.name}:{" "}
        {entry && branch.reachable ? (
          <b>{entry.available_stock}</b>
        ) : (
          <span className="muted">
            {branch.reachable ? "not listed" : "unavailable"}
          </span>
        )}
      </small>
    );
  });
}

/** Adds the item to a branch that does not list it, after a confirmation. */
function AddToBranch({
  branch,
  itemId,
  added,
}: {
  branch: BranchStock;
  itemId: number;
  added: () => void;
}) {
  const { notify } = useApp();
  const [confirming, setConfirming] = useState(false),
    [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  async function add() {
    setBusy(true);
    setError("");
    try {
      const { data } = await api.post<{ branch: string; created: boolean }>(
        `/items/${itemId}/branches`,
        { host: branch.host },
      );
      notify(
        data.created
          ? `Item added to ${data.branch} with no stock.`
          : `${data.branch} already has this item.`,
      );
      added();
    } catch (e) {
      setError(errorText(e));
      setBusy(false);
    }
  }
  if (!confirming)
    return (
      <Button
        type="button"
        variant="secondary"
        aria-label={`Add to ${branch.name}`}
        onClick={() => setConfirming(true)}
      >
        Add to this branch
      </Button>
    );
  return (
    <div className="branch-add">
      <p>
        Add this item to <b>{branch.name}</b>? It keeps the same SKU, barcode,
        price and warranty, and starts with no stock.
      </p>
      <ErrorBox message={error} />
      <div className="row-actions">
        <Button
          type="button"
          variant="secondary"
          disabled={busy}
          onClick={() => {
            setConfirming(false);
            setError("");
          }}
        >
          Cancel
        </Button>
        <Button type="button" disabled={busy} onClick={add}>
          {busy ? "Adding…" : "Add item"}
        </Button>
      </div>
    </div>
  );
}

/** The item's stock in every other branch, for the item details dialog. */
export function BranchStockTable({
  branches,
  loading,
  itemId,
  canAdd,
  added,
}: {
  branches: BranchStock[];
  loading: boolean;
  itemId: number;
  /** Administrators can add an active item to a branch that does not list it. */
  canAdd: boolean;
  added: () => void;
}) {
  if (!loading && !branches.length) return null;
  return (
    <section
      className="supplier-stock branch-stock"
      aria-label="Stock in other branches"
    >
      <h3>Stock in other branches</h3>
      {loading ? (
        <p className="muted">Checking other branches…</p>
      ) : (
        <>
          <p className="muted">
            Matched by SKU or barcode. Administrators can move stock with Branch
            transfers.
          </p>
          <div className="table-scroll">
            <table>
              <thead>
                <tr>
                  <th>Branch</th>
                  <th>Available</th>
                  <th>On hand</th>
                </tr>
              </thead>
              <tbody>
                {branches.map((branch) => {
                  const { entry, text } = describe(branch, itemId);
                  return (
                    <tr key={branch.name}>
                      <td>
                        {branch.name}
                        {entry && !entry.active && (
                          <small>Inactive in that branch</small>
                        )}
                      </td>
                      {entry && branch.reachable ? (
                        <>
                          <td>
                            <strong>
                              {entry.available_stock} {entry.unit}(s)
                            </strong>
                          </td>
                          <td>
                            {entry.stock} {entry.unit}(s)
                          </td>
                        </>
                      ) : (
                        <td colSpan={2} className="muted">
                          {text}
                          {canAdd && branch.reachable && (
                            <AddToBranch
                              branch={branch}
                              itemId={itemId}
                              added={added}
                            />
                          )}
                        </td>
                      )}
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </>
      )}
    </section>
  );
}
