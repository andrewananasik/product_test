"use client";

import { MaterialIcon } from "./material-icon";
import { AntdRegistry } from "@ant-design/nextjs-registry";
import { Checkbox, ConfigProvider, DatePicker, Input, Select } from "antd";
import type { ThemeConfig } from "antd";
import ruRU from "antd/locale/ru_RU";
import dayjs from "dayjs";
import "dayjs/locale/ru";
import { useState } from "react";
import { catalogSearchLimit } from "../lib/catalog-filters";
import type { CatalogFilters } from "../lib/catalog-filters";
import { catalogHref } from "../lib/participants";
import type { Viewer } from "../lib/participants";

dayjs.locale("ru");

const queryDateFormat = "YYYY-MM-DD";
const catalogTheme: ThemeConfig = {
  token: {
    fontFamily: "var(--font-ui)",
    colorText: "#20211f",
    colorBorder: "#d9dee7",
    colorTextPlaceholder: "#20211f",
    colorTextQuaternary: "#5d6572",
    colorPrimary: "#1668dc",
    // Matches --radius-control in globals.css.
    borderRadius: 8,
    lineWidthFocus: 2,
    controlHeight: 44,
    fontSize: 16,
  },
  components: {
    Checkbox: { colorBorder: "#7c8899", controlInteractiveSize: 16 },
    Select: { optionSelectedFontWeight: 400 },
  },
};

function SelectFilter({ name, label, all, options, initialValue }: {
  name: "city" | "topic";
  label: string;
  all: string;
  options: string[];
  initialValue: string;
}) {
  const [value, setValue] = useState(initialValue);
  const id = `catalog-${name}`;

  return (
    <div className="catalog-field catalog-select-field">
      <label id={`${id}-label`} htmlFor={id}>{label}</label>
      <Select
        id={id}
        aria-labelledby={`${id}-label`}
        className="catalog-control"
        suffix={<MaterialIcon name="expand_more" />}
        options={[{ label: all, value: "" }, ...options.map((option) => ({ label: option, value: option }))]}
        value={value}
        onChange={setValue}
        virtual={false}
      />
      <input type="hidden" name={name} value={value} />
    </div>
  );
}

function DateFilter({ name, label, initialValue, invalid }: {
  name: "from" | "to";
  label: string;
  initialValue: string;
  invalid: boolean;
}) {
  const [value, setValue] = useState(() => initialValue ? dayjs(initialValue) : null);
  const id = `catalog-${name}`;

  return (
    <div className="catalog-field catalog-date-field">
      <label htmlFor={id}>{label}</label>
      <DatePicker
        id={id}
        className="catalog-control"
        suffix={<MaterialIcon name="calendar_today" />}
        allowClear={{ clearIcon: <MaterialIcon name="close" /> }}
        prevIcon={<MaterialIcon name="chevron_left" />}
        nextIcon={<MaterialIcon name="chevron_right" />}
        superPrevIcon={<MaterialIcon name="keyboard_double_arrow_left" />}
        superNextIcon={<MaterialIcon name="keyboard_double_arrow_right" />}
        classNames={{ popup: { root: "catalog-date-popup" } }}
        value={value}
        onChange={setValue}
        format="DD.MM.YYYY"
        placeholder="дд.мм.гггг"
        status={invalid ? "error" : undefined}
        aria-invalid={invalid || undefined}
        aria-describedby={invalid ? "catalog-date-error" : undefined}
      />
      <input type="hidden" name={name} value={value?.format(queryDateFormat) ?? ""} />
    </div>
  );
}

export function CatalogFilterForm({ cities, topics, filters, viewer, dateError }: {
  cities: string[];
  topics: string[];
  filters: CatalogFilters;
  viewer: Viewer;
  dateError: boolean;
}) {
  const [available, setAvailable] = useState(filters.available);

  return (
    <AntdRegistry>
      <ConfigProvider locale={ruRU} theme={catalogTheme}>
        <form className="catalog-filters" action="/" method="get" role="search" aria-label="Поиск и фильтры мероприятий">
          {viewer !== "guest" ? <input type="hidden" name="participant" value={viewer} /> : null}
          <div className="catalog-field catalog-search-field">
            <label htmlFor="catalog-search">Поиск</label>
            <Input id="catalog-search" className="catalog-control" type="search" name="q" placeholder="Название, тема или площадка" maxLength={catalogSearchLimit} defaultValue={filters.q} />
          </div>
          <SelectFilter name="city" label="Город" all="Все города" options={cities} initialValue={filters.city} />
          <SelectFilter name="topic" label="Тема" all="Все темы" options={topics} initialValue={filters.topic} />
          <DateFilter name="from" label="Дата с" initialValue={filters.from} invalid={dateError} />
          <DateFilter name="to" label="Дата по" initialValue={filters.to} invalid={dateError} />
          {dateError ? (
            <div className="catalog-filter-error catalog-empty">
              <p id="catalog-date-error">Дата окончания должна быть не раньше даты начала.</p>
              <a className="account-link account-link-outline" href={catalogHref(viewer)}>Сбросить фильтры</a>
            </div>
          ) : null}
          <div className="catalog-filter-actions">
            <Checkbox
              className="catalog-available"
              classNames={{ icon: "catalog-checkbox-box" }}
              name="available"
              value="1"
              checked={available}
              onChange={(event) => setAvailable(event.target.checked)}
            >
              Только со свободными местами
            </Checkbox>
          </div>
          <button className="account-link account-link-outline catalog-apply" type="submit">Найти</button>
        </form>
      </ConfigProvider>
    </AntdRegistry>
  );
}
