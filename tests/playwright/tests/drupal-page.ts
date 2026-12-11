import { APIResponse, Page } from "@playwright/test";
import path from "node:path";
import * as cp from "node:child_process";
import { Shescape } from "shescape";
import { ChildProcess } from "node:child_process";
import util from "util";

const shescape = new Shescape({
  shell: true,
  flagProtection: false,
});

export interface ExpandSelectOptions {
  selector: string;
  hover?: string;
}

export enum HighlightElementType {
  Ellipse = "ellipse",
  Rectangle = "rectangle",
}

interface HighlightElementOptions {
  selector: string;
  type?: HighlightElementType;
  offset?: int;
  width?: int;
  radius?: int;
}

interface RevealMousePointerOptions {
  selector: string;
}

export class DrupalPage {
  private page: Page;
  private locale: string;
  private context: string;

  constructor(
    page: Page,
    {
      context = "drupal",
      locale = "da",
    }: { context?: string; locale?: string } = {},
  ) {
    this.page = page;
    this.context = context;
    this.locale = locale;
  }

  async goToPath(path: string, options = {}) {
    path = path.replace(/^\/+/, "");
    const url = `/${this.locale}/${path}`;
    console.debug(`
going to ${url} …`);
    return this.page.goto(url, options);
  }

  async takeScreenshot(
    name: string,
    {
      selector = "body",
    }: {
      selector?: string;
    } = {},
  ): Promise<any> {
    const filePath = path.join(
      `/docs/user-manual/${this.locale}/images/generated/`,
      this.context,
      name + ".png",
    );
    const pagePath = this.page.url().replace(process.env.BASEURL ?? "", "");
    console.debug(`
screenshooting ${selector}
            on ${pagePath}
          into ${filePath}`);
    // https://playwright.dev/docs/api/class-page#page-screenshot
    return this.page.locator(selector).screenshot({
      path: filePath,
      animations: "disabled",
      style: `
header.region-sticky--is-sticky,
header.region-sticky--is-sticky + .sticky-shadow {
  display: none;
}
`,
    });
  }

  async drush(...args: string[]): Promise<any> {
    const command = `vendor/bin/drush ${shescape.escapeAll(args).join(" ")}`;
    console.debug("drush", args, { command });

    // https://stackoverflow.com/a/64135437
    return util.promisify(cp.exec)(command, { cwd: process.env.DDEV_APPROOT });
  }

  async expandSelect(options: ExpandSelectOptions) {
    return this.invokeFunction("expandSelect", options);
  }

  async highlightElement(options: HighlightElementOptions) {
    return this.invokeFunction("highlightElement", options);
  }

  async revealMousePointer(options: RevealMousePointerOptions) {
    return this.invokeFunction("revealMousePointer", options);
  }

  private async invokeFunction(name: string, options = {}) {
    // https://playwright.dev/docs/api/class-page#page-add-style-tag
    await this.page.addStyleTag({
      url: "http://web/modules/custom/os2forms_f2/modules/os2forms_test_playwright/assets/module.css",
    });

    // https://playwright.dev/docs/api/class-page#page-add-script-tag
    return this.page.addScriptTag({
      type: "module",
      content: `
import { ${name} as f} from "http://web/modules/custom/os2forms_f2/modules/os2forms_f2_test/js/module.js";
    f(${JSON.stringify(options)})
    `,
    });
  }
}
