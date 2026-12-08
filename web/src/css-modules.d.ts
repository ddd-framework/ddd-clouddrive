// The class map of a CSS module (`*.module.css`): the build (tsup / esbuild `local-css`) gives each class a scoped name
// and writes the rules into the package's stylesheet `dist/styles.css`.
declare module '*.module.css' {
  const classNames: Readonly<Record<string, string>>;
  export default classNames;
}
