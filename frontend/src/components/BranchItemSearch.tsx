import { useEffect, useState } from "react";
import { Search } from "lucide-react";
import { api, errorText, type BranchItem, type BranchItems } from "../api";
import { Button, ErrorBox, Field } from "./shared";

/** Finds the product being added in the other branches, so it can keep the same SKU. */
export function BranchItemSearch({
  name,
  selected,
  select,
}: {
  /** The item name typed so far; searched when nothing else was entered. */
  name: string;
  selected: BranchItem | null;
  select: (item: BranchItem | null) => void;
}) {
  const [text, setText] = useState("");
  const [branches, setBranches] = useState<BranchItems[] | null>(null),
    [error, setError] = useState(""),
    [loading, setLoading] = useState(false);
  const search = (text.trim() || name.trim()).slice(0, 255);
  useEffect(() => {
    setBranches(null);
    setError("");
    setLoading(false);
    if (selected || search.length < 2) return;
    let live = true;
    setLoading(true);
    const timer = setTimeout(() => {
      api
        .get<{ branches: BranchItems[] }>("/items/branch-search", {
          params: { search },
        })
        .then((r) => {
          if (live) setBranches(r.data.branches);
        })
        .catch((e) => {
          if (live) setError(errorText(e));
        })
        .finally(() => {
          if (live) setLoading(false);
        });
    }, 600);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [search, selected]);

  if (selected)
    return (
      <div className="notice wide branch-search-selected">
        <span>
          This item will use SKU <b>{selected.sku}</b>, the same as the other
          branch.
        </span>
        <Button type="button" variant="secondary" onClick={() => select(null)}>
          Use a new SKU instead
        </Button>
      </div>
    );
  return (
    <div className="wide branch-search">
      <Field label="Find in other branches">
        <input
          type="search"
          value={text}
          maxLength={255}
          autoComplete="off"
          placeholder="Search SKU, name or barcode"
          onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => {
            // Enter must not save the unfinished item.
            if (e.key === "Enter") e.preventDefault();
          }}
        />
      </Field>
      <p className="form-help">
        If another branch already has this product, use its SKU so both branches
        see each other’s stock.
      </p>
      <ErrorBox message={error} />
      <div aria-live="polite">
        {loading && (
          <p className="form-help">
            <Search size={14} /> Searching other branches…
          </p>
        )}
        {branches?.length === 0 && (
          <p className="form-help">No other branch is set up.</p>
        )}
        {branches?.map((branch) => (
          <section key={branch.name} aria-label={branch.name}>
            <h4>{branch.name}</h4>
            {!branch.items.length && (
              <p className="form-help">
                {branch.reachable
                  ? "No matching item. A new SKU will be created."
                  : "Could not reach this branch."}
              </p>
            )}
            <ul>
              {branch.items.map((found) => (
                <li key={found.sku}>
                  <span>
                    <b>{found.sku}</b> {found.name}
                    <small>
                      {found.available_stock} available
                      {found.here &&
                        (found.here.deleted
                          ? " · deleted in this branch"
                          : ` · already in this branch as ${found.here.name}`)}
                    </small>
                  </span>
                  <Button
                    type="button"
                    variant="secondary"
                    disabled={!!found.here}
                    aria-label={`Use SKU ${found.sku}`}
                    onClick={() => select(found)}
                  >
                    Use this SKU
                  </Button>
                </li>
              ))}
            </ul>
          </section>
        ))}
      </div>
    </div>
  );
}
