import { useState, type ReactNode } from "react";
import { ArrowLeftRight, RefreshCw, Search, Send } from "lucide-react";
import {
  label,
  type IncomingTransfer,
  type IncomingTransfers,
  type Page,
  type StockTransfer,
} from "../api";
import {
  Button,
  Empty,
  Heading,
  Pager,
  Status,
  Time,
} from "../components/shared";
import { SyncItems } from "../components/SyncItems";
import { TransferDetails } from "../components/TransferDetails";
import { TransferForm } from "../components/TransferForm";
import { TransferReview } from "../components/TransferReview";
import { useLoad } from "../hooks";

const statuses = [
  "in_transit",
  "receiving",
  "received",
  "rejected",
  "cancelled",
];
export const transferBadge = (status: string) =>
  status === "received"
    ? "green"
    : status === "rejected"
      ? "red"
      : status === "cancelled"
        ? "neutral"
        : "amber";

function TransferCard({
  entry,
  branch,
  badge,
  reason,
  action,
}: {
  entry: Pick<
    StockTransfer,
    "reference" | "note" | "sent_by" | "sent_at" | "lines"
  >;
  branch: string;
  badge?: ReactNode;
  reason?: string | null;
  action: ReactNode;
}) {
  return (
    <li>
      <div className="transfer-card-head">
        <strong>{entry.reference}</strong>
        {badge}
        <span>{branch}</span>
      </div>
      <div className="transfer-card-lines">
        {entry.lines.slice(0, 3).map((line) => (
          <div key={line.position}>
            <strong>
              {line.quantity} × {line.name}
            </strong>
            <small>{line.sku}</small>
          </div>
        ))}
        {entry.lines.length > 3 && (
          <small>and {entry.lines.length - 3} more</small>
        )}
      </div>
      {entry.note && <small>Note: {entry.note}</small>}
      {reason && <small>Reason: {reason}</small>}
      <div className="transfer-card-foot">
        <small>
          {entry.sent_by} · <Time value={entry.sent_at} />
        </small>
        {action}
      </div>
    </li>
  );
}

export function Transfers() {
  const [search, setSearch] = useState("");
  const [direction, setDirection] = useState("");
  const [status, setStatus] = useState("");
  const [page, setPage] = useState(1);
  const [sending, setSending] = useState(false);
  const [syncing, setSyncing] = useState(false);
  const [review, setReview] = useState<IncomingTransfer | null>(null);
  const [details, setDetails] = useState<StockTransfer | null>(null);
  const incoming = useLoad<IncomingTransfers>("/transfers/incoming");
  const records = useLoad<Page<StockTransfer>>(
    `/transfers?${new URLSearchParams({ search, direction, status, page: String(page) })}`,
  );
  const refresh = () => {
    incoming.reload();
    records.reload();
  };
  const branches = incoming.data?.branches || [];

  return (
    <>
      <Heading
        title="Branch transfers"
        subtitle="Send stock to another branch and receive what they send you."
        actions={
          <>
            <Button variant="secondary" onClick={refresh}>
              <RefreshCw size={16} /> Refresh
            </Button>
            <Button variant="secondary" onClick={() => setSyncing(true)}>
              <ArrowLeftRight size={16} /> Sync items
            </Button>
            <Button onClick={() => setSending(true)}>
              <Send size={16} /> Send stock
            </Button>
          </>
        }
      />
      {syncing && <SyncItems close={() => setSyncing(false)} />}
      <div className="transfer-columns">
        <section className="panel" aria-label="Waiting for you">
          <div className="panel-title">
            <h2>Waiting for you to receive</h2>
          </div>
          <Status {...incoming} retry={incoming.reload}>
            {branches
              .filter((branch) => !branch.reachable)
              .map((branch) => (
                <p className="notice" key={branch.host}>
                  Could not reach {branch.name}. Transfers it sent may be
                  missing here. Refresh to try again.
                </p>
              ))}
            {incoming.data && !branches.length && (
              <p className="notice">No other branch is set up for transfers.</p>
            )}
            {incoming.data?.transfers.length ? (
              <ul className="transfer-list">
                {incoming.data.transfers.map((entry) => (
                  <TransferCard
                    key={entry.uuid}
                    entry={entry}
                    branch={`From ${entry.branch_name}`}
                    action={
                      <Button
                        aria-label={`Review ${entry.reference}`}
                        onClick={() => setReview(entry)}
                      >
                        Review
                      </Button>
                    }
                  />
                ))}
              </ul>
            ) : (
              <p className="muted transfer-none">Nothing is waiting.</p>
            )}
          </Status>
        </section>
        <section className="panel" aria-label="Transfers">
          <div className="panel-title">
            <h2>Transfers</h2>
          </div>
          <div className="toolbar">
            <div className="search">
              <Search size={17} />
              <input
                aria-label="Search transfers"
                placeholder="Search reference, item or serial"
                maxLength={200}
                value={search}
                onChange={(event) => {
                  setSearch(event.target.value);
                  setPage(1);
                }}
              />
            </div>
            <select
              aria-label="Direction"
              value={direction}
              onChange={(event) => {
                setDirection(event.target.value);
                setPage(1);
              }}
            >
              <option value="">Sent and received</option>
              <option value="out">Sent</option>
              <option value="in">Incoming</option>
            </select>
            <select
              aria-label="Transfer status"
              value={status}
              onChange={(event) => {
                setStatus(event.target.value);
                setPage(1);
              }}
            >
              <option value="">All statuses</option>
              {statuses.map((value) => (
                <option key={value} value={value}>
                  {label(value)}
                </option>
              ))}
            </select>
          </div>
          <Status {...records} retry={records.reload}>
            {records.data?.data.length ? (
              <ul className="transfer-list">
                {records.data.data.map((entry) => (
                  <TransferCard
                    key={entry.id}
                    entry={entry}
                    branch={`${entry.direction === "out" ? "To" : "From"} ${entry.branch_name}`}
                    badge={
                      <span className={`badge ${transferBadge(entry.status)}`}>
                        {label(entry.status)}
                      </span>
                    }
                    reason={entry.close_reason}
                    action={
                      <Button
                        variant="secondary"
                        aria-label={`View ${entry.reference}`}
                        onClick={() => setDetails(entry)}
                      >
                        View
                      </Button>
                    }
                  />
                ))}
              </ul>
            ) : (
              <Empty
                title="No transfers found"
                text="Transfers sent to or received from other branches appear here."
              />
            )}
            <Pager page={records.data} setPage={setPage} />
          </Status>
        </section>
      </div>
      {sending && (
        <TransferForm close={() => setSending(false)} done={refresh} />
      )}
      {review && (
        <TransferReview
          transfer={review}
          close={() => setReview(null)}
          done={refresh}
        />
      )}
      {details && (
        <TransferDetails
          transfer={details}
          close={() => setDetails(null)}
          done={refresh}
        />
      )}
    </>
  );
}
