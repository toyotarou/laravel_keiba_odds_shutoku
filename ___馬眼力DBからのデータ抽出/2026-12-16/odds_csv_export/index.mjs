// odds_csv_export
// 馬眼力のDB（horse_odds_finder）に読み取り専用でSELECTを実行し、結果をCSVファイルに保存するMCPサーバ
// CSVの保存先：このフォルダの1つ上の output フォルダ
// 作成者: Hideyuki Toyoda
import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { z } from "zod";
import mysql from "mysql2";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const SCRIPT_DIR = path.dirname(fileURLToPath(import.meta.url));
const OUTPUT_DIR = process.env.CSV_OUTPUT_DIR || path.join(SCRIPT_DIR, "..", "output");
fs.mkdirSync(OUTPUT_DIR, { recursive: true });

// CSVの1マス分の文字列を作る
function toCsvCell(value) {
  if (value === null || value === undefined) return "";
  let text = Buffer.isBuffer(value)
    ? value.toString("utf8")
    : typeof value === "object"
      ? JSON.stringify(value)
      : String(value);
  if (/[",\r\n]/.test(text)) text = '"' + text.replace(/"/g, '""') + '"';
  return text;
}

// SELECT（またはWITH）1文だけを通す
function checkReadOnlySql(sql) {
  const body = sql.trim().replace(/;\s*$/, "");
  if (body.includes(";")) throw new Error("1回に1つのSELECTだけ実行できます");
  if (!/^(select|with)\b/i.test(body)) throw new Error("SELECT（またはWITH）で始まる文だけ実行できます");
  return body;
}

// SELECTの結果をCSVに書き出す
async function exportQueryToCsv(sql, fileName) {
  const body = checkReadOnlySql(sql);
  if (!/^[A-Za-z0-9_\-]+\.csv$/.test(fileName)) {
    throw new Error("ファイル名は英数字・_・- だけで、.csv で終わる名前にしてください");
  }
  const filePath = path.join(OUTPUT_DIR, fileName);
  const tempPath = filePath + ".writing";

  const connection = mysql.createConnection({
    host: process.env.MYSQL_HOST || "127.0.0.1",
    port: Number(process.env.MYSQL_PORT || 13306),
    user: process.env.MYSQL_USER,
    password: process.env.MYSQL_PASS,
    database: process.env.MYSQL_DB || "horse_odds_finder",
    dateStrings: true,
    charset: "utf8mb4",
  });
  const promiseConnection = connection.promise();

  try {
    await promiseConnection.query("SET SESSION TRANSACTION READ ONLY");
    await promiseConnection.query("START TRANSACTION READ ONLY");

    const output = fs.createWriteStream(tempPath, { encoding: "utf8" });
    output.write("﻿");
    let columnNames = [];
    let rowCount = 0;
    const previewRows = [];

    await new Promise((resolve, reject) => {
      const query = connection.query({ sql: body, rowsAsArray: true });
      query.on("error", reject);
      query.on("fields", (fields) => {
        columnNames = fields.map((field) => field.name);
        output.write(columnNames.map(toCsvCell).join(",") + "\r\n");
      });
      query.on("result", (row) => {
        rowCount++;
        if (previewRows.length < 5) previewRows.push(row);
        const canContinue = output.write(row.map(toCsvCell).join(",") + "\r\n");
        if (!canContinue) {
          connection.pause();
          output.once("drain", () => connection.resume());
        }
      });
      query.on("end", resolve);
    });

    await new Promise((resolve, reject) => output.end((error) => (error ? reject(error) : resolve())));
    fs.renameSync(tempPath, filePath);
    await promiseConnection.query("ROLLBACK");

    return { file: filePath, rowCount, columns: columnNames, previewRows };
  } finally {
    connection.end();
  }
}

const server = new McpServer({ name: "odds_csv_export", version: "1.0.0" });

server.registerTool(
  "export_query_to_csv",
  {
    description:
      "馬眼力のDB（horse_odds_finder）に読み取り専用でSELECTを1つ実行し、結果を output フォルダにCSV（UTF-8・BOM付き）で保存する。返事は件数・列名・先頭5行だけ。",
    inputSchema: {
      sql: z.string().describe("SELECT（またはWITH）で始まる1つの文"),
      file_name: z.string().describe("保存するファイル名（英数字・_・- と .csv）"),
    },
  },
  async ({ sql, file_name }) => {
    try {
      const result = await exportQueryToCsv(sql, file_name);
      return { content: [{ type: "text", text: JSON.stringify(result, null, 2) }] };
    } catch (error) {
      return { content: [{ type: "text", text: "エラー: " + error.message }], isError: true };
    }
  }
);

await server.connect(new StdioServerTransport());
