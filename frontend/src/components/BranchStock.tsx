import type { BranchStock } from "../api";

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

/** The item's stock in every other branch, for the item details dialog. */
export function BranchStockTable({
  branches,
  loading,
  itemId,
}: {
  branches: BranchStock[];
  loading: boolean;
  itemId: number;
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
