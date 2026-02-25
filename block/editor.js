(function (wp) {
  const el = wp.element.createElement;
  const useEffect = wp.element.useEffect;
  const useMemo = wp.element.useMemo;
  const useState = wp.element.useState;
  const registerBlockType = wp.blocks.registerBlockType;
  const SelectControl = wp.components.SelectControl;
  const TextControl = wp.components.TextControl;
  const Button = wp.components.Button;
  const BaseControl = wp.components.BaseControl;
  const Spinner = wp.components.Spinner;
  const Notice = wp.components.Notice;
  const PanelBody = wp.components.PanelBody;
  const Placeholder = wp.components.Placeholder;
  const InspectorControls = wp.blockEditor.InspectorControls;
  const MediaUpload = wp.blockEditor.MediaUpload;
  const MediaUploadCheck = wp.blockEditor.MediaUploadCheck;
  const useBlockProps = wp.blockEditor.useBlockProps;
  const apiFetch = wp.apiFetch;
  const ServerSideRender = wp.serverSideRender;

  function createEditComponent(blockLabel) {
    return function (props) {
      const attributes = props.attributes;
      const setAttributes = props.setAttributes;
      const blockProps = useBlockProps();

      const [loading, setLoading] = useState(true);
      const [error, setError] = useState("");
      const [components, setComponents] = useState([]);

      useEffect(function () {
        apiFetch({ path: "/esidcm-components/v1/components" })
          .then(function (result) {
            setComponents((result && result.components) || []);
            setLoading(false);
          })
          .catch(function () {
            setError("No fue posible cargar componentes desde la API.");
            setLoading(false);
          });
      }, []);

      const selectedComponent = useMemo(
        function () {
          return components.find(function (component) {
            return component.name === attributes.componentName;
          });
        },
        [components, attributes.componentName]
      );

      const componentOptions = [{ label: "Selecciona un componente", value: "" }].concat(
        components.map(function (component) {
          return { label: component.name, value: component.name };
        })
      );

      const propsObject = attributes.props || {};
      const dynamicFields = selectedComponent
        ? selectedComponent.prop_schema || []
        : [];

      const updateProp = function (propName, value) {
        const nextProps = Object.assign({}, propsObject, {});
        nextProps[propName] = value;
        setAttributes({ props: nextProps });
      };

      if (loading) {
        return el(
          "div",
          blockProps,
          el(Placeholder, { label: blockLabel }, el(Spinner))
        );
      }

      return el(
        "div",
        blockProps,
        error
          ? el(Notice, { status: "error", isDismissible: false }, error)
          : null,
        el(
          InspectorControls,
          {},
          el(
            PanelBody,
            { title: "Configuracion", initialOpen: true },
            el(SelectControl, {
              label: "Componente",
              value: attributes.componentName || "",
              options: componentOptions,
              onChange: function (value) {
                setAttributes({ componentName: value, props: {} });
              },
            }),
            dynamicFields.map(function (propDef) {
              const propName = propDef.name;
              const propType = propDef.type || "text";
              if (propType === "image") {
                return el(
                  BaseControl,
                  { key: "inspector-" + propName, label: propName },
                  el(
                    "div",
                    { style: { marginBottom: "8px" } },
                    propsObject[propName]
                      ? el("img", {
                          src: propsObject[propName],
                          alt: propName,
                          style: {
                            display: "block",
                            width: "100%",
                            height: "auto",
                            maxWidth: "240px",
                            borderRadius: "6px",
                            border: "1px solid #d1d5db",
                          },
                        })
                      : null
                  ),
                  el(
                    MediaUploadCheck,
                    {},
                    el(MediaUpload, {
                      onSelect: function (media) {
                        const imageUrl = (media && media.url) || "";
                        updateProp(propName, imageUrl);
                      },
                      allowedTypes: ["image"],
                      value: propsObject[propName] || "",
                      render: function (renderProps) {
                        return el(
                          "div",
                          { style: { display: "flex", gap: "8px", flexWrap: "wrap" } },
                          el(
                            Button,
                            {
                              variant: "secondary",
                              onClick: renderProps.open,
                            },
                            propsObject[propName] ? "Cambiar imagen" : "Seleccionar imagen"
                          ),
                          propsObject[propName]
                            ? el(
                                Button,
                                {
                                  variant: "tertiary",
                                  onClick: function () {
                                    updateProp(propName, "");
                                  },
                                },
                                "Quitar"
                              )
                            : null
                        );
                      },
                    })
                  )
                );
              }

              if (propType === "date") {
                return el(TextControl, {
                  key: "inspector-" + propName,
                  label: propName,
                  type: "date",
                  value: propsObject[propName] || "",
                  onChange: function (value) {
                    updateProp(propName, value);
                  },
                });
              }

              if (propType === "url") {
                return el(TextControl, {
                  key: "inspector-" + propName,
                  label: propName,
                  type: "url",
                  value: propsObject[propName] || "",
                  onChange: function (value) {
                    updateProp(propName, value);
                  },
                });
              }

              if (propType === "target") {
                return el(SelectControl, {
                  key: "inspector-" + propName,
                  label: propName,
                  value: propsObject[propName] || "_self",
                  options: [
                    { label: "_self", value: "_self" },
                    { label: "_blank", value: "_blank" },
                  ],
                  onChange: function (value) {
                    updateProp(propName, value);
                  },
                });
              }

              return el(TextControl, {
                key: "inspector-" + propName,
                label: propName,
                value: propsObject[propName] || "",
                onChange: function (value) {
                  updateProp(propName, value);
                },
              });
            })
          )
        ),
        !attributes.componentName
          ? el(
              Placeholder,
              { label: blockLabel },
              el("p", null, "Selecciona un componente en el panel lateral.")
            )
          : el(
              "div",
              { className: "esidcm-components-editor-preview" },
              el("p", null, "Componente: ", el("strong", null, attributes.componentName)),
              el(ServerSideRender, {
                block: props.name,
                attributes: attributes,
              })
            )
      );
    };
  }

  const baseSettings = {
    save: function () {
      return null;
    },
  };

  registerBlockType(
    "esidcm/components",
    Object.assign({}, baseSettings, {
      edit: createEditComponent("ESIDCM Component"),
    })
  );

})(window.wp);
