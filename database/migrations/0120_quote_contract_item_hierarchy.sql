-- Sub-items on quotes and contracts, matching invoice_items.parent_item_id (0116).
ALTER TABLE quote_items
    ADD COLUMN parent_item_id INT NULL,
    ADD CONSTRAINT fk_quote_items_parent
        FOREIGN KEY (parent_item_id) REFERENCES quote_items(id) ON DELETE SET NULL;

ALTER TABLE contract_items
    ADD COLUMN parent_item_id INT NULL,
    ADD CONSTRAINT fk_contract_items_parent
        FOREIGN KEY (parent_item_id) REFERENCES contract_items(id) ON DELETE SET NULL;
