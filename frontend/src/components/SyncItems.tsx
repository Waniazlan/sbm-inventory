import { useState } from "react";
import {
  ArrowDownLeft,
  ArrowUpRight,
  ChevronDown,
  CircleCheck,
  CloudOff,
  LoaderCircle,
  RefreshCw,
  Store,
  TriangleAlert,
  type LucideIcon,
} from "lucide-react";
import { api, errorText, type BranchSync } from "../api";
import { useLoad } from "../hooks";
import { Button, ErrorBox, Modal } from "./shared";

const count = (n: number) => `${n} ${n === 1 ? "item" : "items"}`;

/** One direction of the sync, or the items that need a person; opens to list them. */
function SyncGroup({
  icon: Icon,
  tone = "",
  title,
  text,
  items,
}: {
  icon: LucideIcon;
  tone?: "" | "sync-done" | "sync-check";
  title: string;
  text: string;
  items: { sku: string; name: string; reason?: string }[];
}) {
  if (!items.length) return null;
  return (
    <details className={`sync-group ${tone}`} open={items.length <= 5}>
      <summary>
        <span className="sync-icon">
          <Icon size={17} />
        </span>
        <span className="sync-group-title">
          <strong>{title}</strong>
          <small>{text}</small>
        </span>
        <span className="sync-count">{items.length}</span>
        <ChevronDown className="sync-chevron" size={17} />
      </summary>
      <ul>
        {items.map((item) => (
          <li key={item.sku}>
            <strong>{item.name}</strong>
            <small>{item.sku}</small>
            {item.reason && <p>{item.reason}</p>}
          </li>
        ))}
      </ul>
    </details>
  );
}

function SyncBranch({ branch, done }: { branch: BranchSync; done: boolean }) {
  const total = branch.here.length + branch.there.length;
  const [tone, badge] = !branch.reachable
    ? ["red", "Not reachable"]
    : branch.error || branch.remaining
      ? ["amber", "Not finished"]
      : total
        ? done
          ? ["green", `${count(total)} added`]
          : ["amber", `${count(total)} to add`]
        : branch.check.length
          ? ["amber", "Needs checking"]
          : ["green", "Up to date"];
  return (
    <section className="sync-branch" aria-label={branch.name}>
      <header>
        <Store size={18} />
        <h3>{branch.name}</h3>
        <span className={`badge ${tone}`}>{badge}</span>
      </header>
      {!branch.reachable ? (
        <p className="sync-note">
          <CloudOff size={17} /> Could not reach this branch, so nothing was
          compared. Try again shortly.
        </p>
      ) : (
        <>
          {!total && !branch.check.length && !branch.error && (
            <p className="sync-note">
              <CircleCheck size={17} /> Both branches have the same items.
            </p>
          )}
          <SyncGroup
            icon={done ? CircleCheck : ArrowDownLeft}
            tone={done ? "sync-done" : ""}
            title={done ? "Added to this branch" : "Add to this branch"}
            text={`From ${branch.name}`}
            items={branch.here}
          />
          <SyncGroup
            icon={done ? CircleCheck : ArrowUpRight}
            tone={done ? "sync-done" : ""}
            title={`${done ? "Added" : "Add"} to ${branch.name}`}
            text="From this branch"
            items={branch.there}
          />
          <SyncGroup
            icon={TriangleAlert}
            tone="sync-check"
            title="Check these yourself"
            text="Not added, to avoid duplicates"
            items={branch.check}
          />
          {branch.remaining > 0 && (
            <p className="sync-note">
              <RefreshCw size={17} /> {count(branch.remaining)} still to add.
              Select Sync again to continue.
            </p>
          )}
          {branch.error && <ErrorBox message={branch.error} />}
        </>
      )}
    </section>
  );
}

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
  const unfinished = branches.some(
    (branch) => branch.remaining > 0 || branch.error,
  );
  const canSync = result ? unfinished : total > 0;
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
      className="sync-dialog"
      title="Sync items"
      subtitle="Give every branch the same items, with the same SKUs."
      close={() => {
        if (!busy) close();
      }}
    >
      <div className="sync-body" aria-live="polite" aria-busy={busy}>
        {preview.loading ? (
          <div className="sync-loading">
            <LoaderCircle className="sync-spin" size={26} />
            <p>Comparing items with the other branches…</p>
          </div>
        ) : preview.error ? (
          <>
            <ErrorBox message={preview.error} />
            <Button variant="secondary" onClick={preview.reload}>
              Try again
            </Button>
          </>
        ) : (
          <>
            <ErrorBox message={error} />
            {!branches.length && (
              <p className="sync-note">
                <Store size={17} /> No other branch is set up.
              </p>
            )}
            {branches.map((branch) => (
              <SyncBranch key={branch.name} branch={branch} done={!!result} />
            ))}
            {!result && total > 0 && (
              <p className="sync-help">
                New items start with no stock and keep the same barcode, price
                and warranty. Items a branch already has will not change.
              </p>
            )}
          </>
        )}
      </div>
      <div className="modal-footer">
        <Button
          type="button"
          variant={canSync || preview.loading ? "secondary" : ""}
          disabled={busy}
          onClick={close}
        >
          {canSync || preview.loading ? "Cancel" : "Done"}
        </Button>
        {canSync && (
          <Button type="button" disabled={busy} onClick={sync}>
            {busy ? (
              <LoaderCircle className="sync-spin" size={16} />
            ) : (
              <RefreshCw size={16} />
            )}
            {busy ? "Syncing…" : result ? "Sync again" : `Sync ${count(total)}`}
          </Button>
        )}
      </div>
    </Modal>
  );
}
