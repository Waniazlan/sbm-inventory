import { useState } from "react";
import { api, errorText, type BranchSync } from "../api";
import { useLoad } from "../hooks";
import { Button, ErrorBox, Modal, Status } from "./shared";

function Entries({
  title,
  items,
}: {
  title: string;
  items: { sku: string; name: string; reason?: string }[];
}) {
  if (!items.length) return null;
  return (
    <details className="sync-items" open={items.length <= 10}>
      <summary>{title}</summary>
      <ul>
        {items.map((item) => (
          <li key={item.sku}>
            <b>{item.sku}</b> {item.name}
            {item.reason && <small>{item.reason}</small>}
          </li>
        ))}
      </ul>
    </details>
  );
}

const count = (n: number) => `${n} ${n === 1 ? "item" : "items"}`;

/** Adds the items each branch is missing, in both directions, after showing them. */
export function SyncItems({ close }: { close: () => void }) {
  const preview = useLoad<{ branches: BranchSync[] }>("/items/sync");
  const [result, setResult] = useState<BranchSync[] | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const branches = result || preview.data?.branches || [];
  const total = branches.reduce(
    (sum, branch) => sum + branch.here.length + branch.there.length,
    0,
  );
  const more = branches.some((branch) => branch.remaining > 0 || branch.error);
  const canSync = result ? more : total > 0;
  async function sync() {
    setBusy(true);
    setError("");
    try {
      const { data } = await api.post<{ branches: BranchSync[] }>(
        "/items/sync",
      );
      setResult(data.branches);
    } catch (caught) {
      setError(errorText(caught));
    } finally {
      setBusy(false);
    }
  }
  return (
    <Modal
      className="transfer-dialog"
      title="Sync items"
      subtitle="Add the items each branch is missing, with the same SKU."
      close={() => {
        if (!busy) close();
      }}
    >
      <div className="transfer-body">
        <Status {...preview} retry={preview.reload}>
          <p className="notice">
            Missing items are added with the same SKU, barcode, price and
            warranty, and no stock. Items a branch already has are not changed.
          </p>
          <ErrorBox message={error} />
          {!branches.length && <p>No other branch is set up.</p>}
          {branches.map((branch) => (
            <section key={branch.name} aria-label={branch.name}>
              <h3>{branch.name}</h3>
              {!branch.reachable ? (
                <p>Could not reach this branch. Nothing was synced with it.</p>
              ) : (
                <>
                  {!branch.here.length && !branch.there.length && (
                    <p>
                      {result
                        ? "Nothing was added."
                        : branch.check.length
                          ? "Nothing to add."
                          : "Both branches have the same items."}
                    </p>
                  )}
                  <Entries
                    title={`${count(branch.here.length)} ${result ? "added" : "to add"} in this branch`}
                    items={branch.here}
                  />
                  <Entries
                    title={`${count(branch.there.length)} ${result ? "added" : "to add"} in ${branch.name}`}
                    items={branch.there}
                  />
                  <Entries
                    title={`${count(branch.check.length)} not added, please check`}
                    items={branch.check}
                  />
                  {branch.remaining > 0 && (
                    <p>
                      {count(branch.remaining)} still to add. Select Sync again.
                    </p>
                  )}
                  <ErrorBox message={branch.error || ""} />
                </>
              )}
            </section>
          ))}
        </Status>
      </div>
      <div className="modal-footer">
        <Button
          type="button"
          variant="secondary"
          disabled={busy}
          onClick={close}
        >
          Close
        </Button>
        {canSync && (
          <Button type="button" disabled={busy} onClick={sync}>
            {busy ? "Syncing…" : result ? "Sync again" : `Sync ${count(total)}`}
          </Button>
        )}
      </div>
    </Modal>
  );
}
